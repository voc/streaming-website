<?php

$OUTPUT_JSON = true;

function formatConference($conference) {
	$features = array(
		'embed' => $conference->get('EMBED', false),
		'relive' => $conference->hasRelive(),
		'feedback' => $conference->hasFeedback(),
		'social' => array(
			'irc' => lowerCaseKeys($conference->get('IRC', null)),
			'twitter' => lowerCaseKeys($conference->get('TWITTER', null)),
		),
	);

	if ($conference instanceof ConferenceJson) {
		$features = $conference->get('features');
	}

	return array(
		'conference' => array(
			'title' => $conference->getTitle(),
			'acronym' => $conference->getAcronym(),
			'organizer' => $conference->getAuthor(),
			'description' => $conference->getDescription(),
			'keywords' => $conference->hasKeywords() ? preg_split('/,\s*/', $conference->getKeywords()) : null,
			'start' => $conference->startsAt() ? $conference->startsAt()->format('c') : null,
			'end' => $conference->endsAt() ? $conference->endsAt()->format('c') : null,
			'streamingConfig' => array(
				//'closed' => null,
				//'unlisted' => $conference->isUnlisted(),
				'features' => $features,
				'schedule' => lowerCaseKeys($conference->get('SCHEDULE')),
				'overviewPage' => array(
					'sections' => formatSections($conference->get('OVERVIEW.GROUPS', [])),
				),
				'html' => array(
					'banner' => $conference->getBannerHtml(),
					'footer' => $conference->getFooterHtml(),
					'not_started' => $conference->getNotStartedHtml(),
				),
				'extraFiles' => $conference->get('EXTRA_FILES'),
			),
			'rooms' => formatRooms($conference, $features),
		),
	);
}

function formatRooms($conference, $features) {
	$struct = [];

	foreach($conference->getRooms() as $room) {
		$config = $conference->get('ROOMS.'.$room->getSlug());

		// remove room config key when value is the default value
		foreach($config as $key => $value) {
			if (array_key_exists($key, $GLOBALS['CONFIG']['ROOM_DEFAULTS'])
				 && $value === $GLOBALS['CONFIG']['ROOM_DEFAULTS'][$key]) {
				unset($config[$key]);
			}
		}

		// remove room features that are already set globally in the conference config
		foreach ($features as $feature => $value) {
			if (isset($config[$feature]) && $config[$feature] === $value) {
				unset($config[$feature]);
			}
		}
		
		// if config is an object, the keys are already in the proper format
		if ($conference instanceof ConferenceJson) {
			return (array) $config;
		}

		$config = lowerCaseKeys($config);

		// cleanup nested config from config.json input
		unset($config['streamingConfig']);
		unset($config['stream']);
		unset($config['streamId']);
		unset($config['guid']);
		unset($config['name']);
		unset($config['slug']);
		unset($config['capacity']);
		if (isset($config['display']) && $config['display'] == $room->getScheduleName()) {
			unset($config['display']);
		}
		if (isset($config['display']) && $config['display'] == $room->getScheduleName()) {
			unset($config['display']);
		}
		if (isset($config['schedule_name']) && $config['schedule_name'] == $room->getDisplay()) {
			unset($config['schedule_name']);
		}
		if (isset($config['chat'])) {
			foreach ($config['chat'] as $k => $v) {
				unset($config[$k]);
			}
		}

		$struct[] = array(
			'guid' => $room->getId(),
			'slug' => $room->getSlug(),
			'name' => $room->getDisplay(),
			'streamId' => $room->getStream(),
			'streamingConfig' => $config ? $config : null,
		);
	}
	return $struct;
}

function formatSections($pageConfig) {
	$struct = [];

	foreach($pageConfig as $sectionTitle => $items)
	{
		$section = array(
			'title' => $sectionTitle,
			'items' => [],
		);

		foreach($items as $item)
		{
			$section['items'][] = array(
				'slug' => $item,
			);
		}
		$struct[] = $section;
	}
	return $struct;
}

function lowerCaseKeys($config)
{
	if (empty($config)) {
		return null;
	}

	// if config is an object, the keys are already in the proper format
	if (is_object($config)) {
		return (array) $config;
	}

	if (is_bool($config)) {
		return $config;
	}

	return array_map(function($item) {
		return is_array($item) ? lowerCaseKeys($item) : $item;
	}, array_change_key_case($config));
}

if (!empty($conference)) {
	$struct = formatConference($conference);
}
else {
	$struct = [];
	$conferences = [];
	// return conferences starting after the given date if "from" parameter is provided
	if (isset($_GET['from'])) {
		// default long in the future
		$to = new DateTime('now');
		$to->add(new DateInterval('P10Y'));
		if (isset($_GET['to'])) {
			$to = DateTime::createFromFormat(DateTime::RFC3339, $_GET['to']);
		}
		if (!$to) {
			header('HTTP/1.1 400 Bad Request');
			echo "Invalid 'to' parameter, expected RFC3339 format\n";
			exit;
		}

		$from = DateTime::createFromFormat(DateTime::RFC3339, $_GET['from']);
		if (!$from) {
			header('HTTP/1.1 400 Bad Request');
			echo "Invalid 'from' parameter, expected RFC3339 format\n";
			exit;
		}
		$conferences = array_values(array_filter(
			Conferences::getConferencesSorted(),
			fn($conference): bool => $from <= $conference->endsAt() && $to >= $conference->startsAt()
		));
	} else {
		// return active conferences if no "from" parameter is given
		$conferences = Conferences::getActiveConferences();
	}
	foreach ($conferences as $conference)
	{
		$struct[] = formatConference($conference);
	}
}

header('Content-Type: application/json');
echo json_encode($struct, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
