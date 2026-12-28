<?php

class Schedule
{
	private $conference;
	private $program;
	private $mapping = null;
	private $guidMapping = null;
	private $roomGuids = array();
	private $roomScheduleNames = array();

	public function __construct($conference)
	{
		$this->conference = $conference;
	}

	public function getConference() {
		return $this->conference;
	}

	public function isEnabled() {
		return $this->getConference()->has('SCHEDULE');
	}

	private function isRoomFiltered($room)
	{
		if(!$this->getConference()->has('SCHEDULE.ROOMFILTER'))
			return false;

		$rooms = $this->getConference()->get('SCHEDULE.ROOMFILTER');
		return !in_array($room, $rooms);
	}

	public function getSimulationOffset() {
		return $this->getConference()->get('SCHEDULE.SIMULATE_OFFSET', 0);
	}

	public function getDayIndexOffset() {
		return $this->getConference()->get('SCHEDULE.INDEX_OFFSET', 0);
	}

	public function getScale() {
		return floatval($this->getConference()->get('SCHEDULE.SCALE', 7));
	}

	public function isRoomMapped($scheduleRoom) {
		return $this->findRoomSlug($scheduleRoom) !== null;
	}

	/**
	 * Find the slug of the configured room for a schedule room name.
	 * The name takes priority, the room GUID is only used as fallback.
	 *
	 * Reads $this->roomGuids directly, as this is also called while getSchedule()
	 * is still running; calling getRoomGuid() here would recurse.
	 */
	private function findRoomSlug($scheduleRoom) {
		$mapping = $this->getScheduleToRoomSlugMapping();
		if (isset($mapping[$scheduleRoom])) {
			return $mapping[$scheduleRoom];
		}

		$guid = $this->roomGuids[$scheduleRoom] ?? '';
		if ($guid === '') {
			return null;
		}
		return $this->getGuidToRoomSlugMapping()[$guid] ?? null;
	}

	public function isOptout($event) {
		if (isset($event->recording)) {
			return $event->recording->optout == 'true';
		}
		return false;
	}

	public function getMappedRoom($scheduleRoom) {
		// the GUID fallback needs the room GUIDs from the schedule
		if (!isset($this->program) && $this->getGuidToRoomSlugMapping()) {
			$this->getSchedule();
		}

		return $this->getConference()->getRoomIfExists( $this->findRoomSlug($scheduleRoom) ?? "" );
	}

	public function getScheduleDisplayTime($basetime = null)
	{
		if(is_null($basetime)) {
			$basetime = time();
		}

		return $basetime + $this->getSimulationOffset();
	}

	private function fetchSchedule()
	{
		try {
			$schedule = file_get_contents($this->getScheduleCache());

			if(!$schedule)
				return null;

			return simplexml_load_string($schedule);
		} catch (ErrorException $e) {
			return null;
		}
	}

	public function getRoomGuid($roomName) {
		$this->getSchedule();
		return isset($this->roomGuids[$roomName]) && $this->roomGuids[$roomName] !== ''
			? $this->roomGuids[$roomName]
			: null;
	}

	public function getRoomSchedule(Room $room) {

		// build program, if not really set
		if (!isset($this->program)) {
			$this->getSchedule();
		}

		$roomName = $room->getScheduleName();
		if (!isset($this->program[$roomName])) {
			$guid = $room->getId();
			if ($guid && isset($this->roomScheduleNames[$guid])) {
				$roomName = $this->roomScheduleNames[$guid];
			}
		}
		return isset($this->program[$roomName]) ? $this->program[$roomName] : [];
	}

	public function getSchedule()
	{
		// reuse already computed schedule, if set.
		if (isset($this->program)) {
			return $this->program;
		}

		// download schedule-xml
		$schedule = $this->fetchSchedule();

		// not failing gracefully here will result in a broken page in case
		// no schedule is present
		if(!$schedule)
			return [];

		$program = array();
		$rooms = array();
		$day_idx_offset = $this->getDayIndexOffset();

		// re-calculate day-ends
		// some schedules have long gaps before the first talk or talks that expand beyond the dayend
		// (fiffkon, i look at you)
		// so to be on the safer side we calculate our own daystart/end here
		foreach($schedule->day as $day)
		{
			$daystart = new DateTimeImmutable('+100 year');
			$dayend = new DateTimeImmutable('-100 year');
			$has_events = false;

			foreach($day->room as $room)
			{
				$roomName = (string)$room['name'];
				if($this->isRoomFiltered($roomName))
					continue;

				if(!in_array($roomName, $rooms))
					$rooms[] = $roomName;

				if(!isset($this->roomGuids[$roomName])) {
					$guid = (string)$room['guid'];
					$this->roomGuids[$roomName] = $guid;
					if ($guid)
						$this->roomScheduleNames[$guid] = $roomName;
				}

				foreach($room->event as $event)
				{
					$start = new DateTimeImmutable((string)$event->date);
					$interval = $this->strToInterval((string)$event->duration);
					$end = $start->add($interval);

					$daystart = $start < $daystart ? $start : $daystart;
					$dayend = $end > $dayend ? $end : $dayend;
					$has_events = true;
				}
			}

			if (!$has_events)
				continue;

			// stringify again to store in simplexml
			$day['start'] = $daystart->format('c');
			$day['end'] = $dayend->format('c');
		}


		$daysSorted = [];
		foreach($schedule->day as $day)
		{
			$daysSorted[] = $day;
		}

		usort($daysSorted, function($a, $b): int {
			return strcmp($a['start'], $b['start']);
		});

		$dayidx = 0;
		foreach($daysSorted as $day)
		{
			$dayidx++;
			$daystart = new DateTimeImmutable($day['start']);
			$dayend = new DateTimeImmutable($day['end']);

			$roomidx = 0;
			foreach($rooms as $roomName)
			{
				$roomidx++;
				$laststart = NULL;
				$lastend = NULL;

				if($this->isRoomFiltered($roomName))
					continue;

				$result = $day->xpath("room[@name='".$roomName."']");
				// if this room has no events on this day -> add long gap
				if(!$result) {
					$nextday = $schedule->day[$dayidx];

					// but not if it is the last day
					if(!$nextday) {
						continue;
					}

					$gap = $this->makeEvent($daystart, $dayend);
					$gap['special'] = 'gap';
					$program[$roomName][] = $gap;

					$end = new DateTimeImmutable($nextday['start']);
					$daychange = $this->makeEvent($dayend, $end);
					$daychange['special'] = 'daychange';
					$daychange['title'] = 'Daychange from Day '.($dayidx+$day_idx_offset).' to '.($dayidx+1+$day_idx_offset);
					$daychange['duration'] = 3600;
					$program[$roomName][] = $daychange;
					continue;
				}
				$room = $result[0];

				$eventsSorted = [];
				foreach($room->event as $event)
				{
					$eventsSorted[] = $event;
				}

				usort($eventsSorted, function($a, $b) {
					$a_start = (string)$a->date;
					$b_start = (string)$b->date;

					return strcmp($a_start, $b_start);
				});

				foreach($eventsSorted as $event)
				{
					$start = new DateTimeImmutable((string)$event->date);
					$interval = $this->strToInterval((string)$event->duration);
					$end = $start->add($interval);

					// skip duplicate events in fahrplan source
					if ( $laststart == $start )
					continue;

					if($lastend && $lastend < $start)
					{
						// pause between talks
						$pause = $this->makeEvent($lastend, $start);
						$pause['special'] = 'pause';
						$pause['title'] = round($pause['duration'] / 60).' minutes pause';
						$pause['room_known'] = $this->isRoomMapped($roomName);
						$program[$roomName][] = $pause;
					}
					else if(!$lastend && $daystart < $start)
					{
						// gap before first talk
						$gap = $this->makeEvent($daystart, $start);
						$gap['special'] = 'gap';
						$gap['room_known'] = $this->isRoomMapped($roomName);
						$program[$roomName][] = $gap;
					}

					$personnames = array();
					if(isset($event->persons)) foreach($event->persons->person as $person)
						$personnames[] = (string)$person;

					// normal talk
					$talk = $this->makeEvent($start, $end);
					$talk['guid'] = (string)$event['guid'];
					$talk['code'] = (string)@$event['code'];
					$talk['track'] = (string)$event->track;
					$talk['title'] = (string)$event->title;
					$talk['speaker'] = implode(', ', $personnames);
					$talk['room_known'] = $this->isRoomMapped($roomName);
					$talk['optout'] = $this->isOptout($event);
					$talk['url'] = (string)$event->url;

					$program[$roomName][] = $talk;

					$laststart = $start;
					$lastend = $end;
				}

				if(!$lastend) $lastend = $daystart;
				if($lastend < $dayend)
				{
					// gap after last talk
					$gap = $this->makeEvent($lastend, $dayend);
					$gap['special'] = 'gap';
					$program[$roomName][] = $gap;
				}

				if($dayidx < count($schedule->day))
				{
					// daychange
					$end = new DateTimeImmutable($schedule->day[$dayidx]['start']);
					$daychange = $this->makeEvent($dayend, $end);
					$daychange['special'] = 'daychange';
					$daychange['title'] = 'Daychange from Day '.($dayidx+$day_idx_offset).' to '.($dayidx+1+$day_idx_offset);
					$daychange['duration'] = 3600;
					$program[$roomName][] = $daychange;
				}
			}
		}

		$mapping = $this->getScheduleToRoomSlugMapping();
		if($this->getConference()->has('SCHEDULE.ROOMFILTER'))
		{
			// determine roomfilter
			$roomfilter = $this->getConference()->get('SCHEDULE.ROOMFILTER');

			// map roomfilter-rooms to room-slugs
			$roomfilter = array_map(function($e) use ($mapping) {
				if(isset($mapping[$e]))
					return $mapping[$e];

				return $e;
			}, $roomfilter);

			// sort according to roomfilter ordering
			uksort($program, function($a, $b) use ($roomfilter) {
				return array_search($a, $roomfilter) - array_search($b, $roomfilter);
			});
		}
		$this->program = $program;

		return $this->program;
	}

	private function makeEvent(DateTimeImmutable $from, DateTimeImmutable $to): array {
		return array(
			'fstart' => $from->format('c'),
			'fend' => $to->format('c'),
			'tstart' => $from->format('H:i'),
			'tend' => $to->format('H:i'),

			'start' => $from->getTimestamp(),
			'end' => $to->getTimestamp(),
			'offset' => $from->getOffset(),
			'duration' => $to->getTimestamp() - $from->getTimestamp(),
		);
	}

	private function intervalToDuration(DateInterval $interval): int {
		$one = new DateTimeImmutable();
		$two = $one->add($interval);
		return $two->getTimestamp() - $one->getTimestamp();
	}

	private function strToInterval(string $str): DateInterval
	{
		$parts = explode(':', $str);
		return new DateInterval('PT'.$parts[0].'H'.$parts[1].'M');
	}


	public function getDurationSum()
	{
		$sum = 0;
		$schedule = $this->getSchedule();
		if ($schedule) {
			foreach(reset($schedule) as $event) {
				$sum += $event['duration'];
			}
		}
		return $sum;
	}


	public function getScheduleUrl()
	{
		return $this->getConference()->get('SCHEDULE.URL');
	}


	public function getScheduleCache()
	{
		if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
			return sprintf('C:\tmp\schedule-cache-%s.xml', $this->getConference()->getSlug());
		} else {
			return sprintf('/tmp/schedule-cache-%s.xml', $this->getConference()->getSlug());
		}
	}


	public function getScheduleToRoomSlugMapping()
	{
		if (!$this->mapping) {
			$this->mapping = array();
			foreach($this->getConference()->get('ROOMS') as $slug => $room)
			{
				// json has 'name', config.php has 'SCHEDULE_NAME' and 'DISPLAY'
				$key = $slug;
				if (isset($room['name'])) {
					$key = $room['name'];
				} elseif (isset($room['SCHEDULE_NAME'])) {
					$key = $room['SCHEDULE_NAME'];
				} elseif (isset($room['DISPLAY'])) {
					$key = $room['DISPLAY'];
				}
				$this->mapping[$key] = $slug;
			}
		}
		return $this->mapping;
	}

	private function getGuidToRoomSlugMapping()
	{
		if ($this->guidMapping === null) {
			$this->guidMapping = array();
			foreach($this->getConference()->get('ROOMS') as $slug => $room)
			{
				// json has 'guid', config.php has 'GUID'
				$guid = $room['guid'] ?? $room['GUID'] ?? '';
				if ($guid !== '') {
					$this->guidMapping[$guid] = $slug;
				}
			}
		}
		return $this->guidMapping;
	}
}
