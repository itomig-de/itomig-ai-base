<?php
/**
 * Fake System One provider for DecisionIntegrationTest, served by the PHP built-in web server.
 * The first path segment selects the scenario, e.g. /http-401/v1/systemone
 */

$aRequest = [
	'method' => $_SERVER['REQUEST_METHOD'],
	'path' => $_SERVER['REQUEST_URI'],
	'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
	'body' => json_decode(file_get_contents('php://input'), true),
];
file_put_contents(getenv('DECISION_REQUEST_LOG'), json_encode($aRequest)."\n", FILE_APPEND);

$sScenario = explode('/', trim($_SERVER['REQUEST_URI'], '/'))[0];

if (preg_match('/^http-(\d{3})(-context)?$/', $sScenario, $aMatches) === 1) {
	http_response_code((int) $aMatches[1]);
	echo isset($aMatches[2]) ? 'maximum context length exceeded' : 'request refused';

	return;
}

$aRawBodies = [
	'not-json' => '<html>Bad gateway</html>',
	'no-answers' => '{}',
	'null-value' => '{"answers":{"q":{"type":"noul","noul":null}}}',
	'unknown-type' => '{"answers":{"q":{"type":"ranking"}}}',
	'wrong-id' => '{"answers":{"other":{"type":"noul","noul":0.5}}}',
	'wrong-type' => '{"answers":{"q":{"type":"choice","choice":"a","probabilities":{"a":1},"confidence":1}}}',
];
header('Content-Type: application/json');
if (isset($aRawBodies[$sScenario])) {
	echo $aRawBodies[$sScenario];

	return;
}

// Default scenario: answer every question according to its type
$aAnswers = [];
foreach ($aRequest['body']['questions'] as $sId => $aQuestion) {
	$aAnswers[$sId] = match ($aQuestion['type']) {
		'noul' => ['type' => 'noul', 'noul' => 0.9],
		'choice' => [
			'type' => 'choice',
			'choice' => array_key_first($aQuestion['criteria']),
			'probabilities' => array_fill_keys(array_keys($aQuestion['criteria']), 0.5),
			'confidence' => 0.8,
		],
		'score' => [
			'type' => 'score',
			'score' => 1.5,
			'legend' => $aQuestion['criteria'],
			'probabilities' => array_fill(0, count($aQuestion['criteria']), 0.5),
			'confidence' => 0.7,
		],
	};
}
echo json_encode(['answers' => $aAnswers, 'usage' => ['input_tokens' => 12, 'output_tokens' => 3]]);
