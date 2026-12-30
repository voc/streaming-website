<?php
if(!$conference->hasFeedback())
	throw new NotFoundException('Feedback is disabled');

$info = $_POST;

$feedback = $conference->getFeedback();
if($feedback->validate($info))
{
	$OUTPUT_JSON = true;

	$error = $feedback->getValidationError($info);
	if($error !== null)
	{
		header('HTTP/1.0 400 Bad Request');
		header('Content-Type: application/json');
		echo json_encode(array('error' => $error));
		exit;
	}

	$feedback->store($info);

	header('Content-Type: application/json');
	echo json_encode(true);
	exit;
}

echo $tpl->render(array(
	'page' => 'feedback',
	'title' => 'Give Feedback',
));
