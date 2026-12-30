<?php
/**
 * @copyright   Copyright (C) 2010-2026 Combodo SARL
 * @author      Amine Ait-Ali (Combodo)
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Itomig\iTop\AiBase\Test;

use Combodo\iTop\Test\UnitTest\ItopTestCase;
use Itomig\iTop\Extension\AIBase\Engine\Decision\JevClassifierDecisionEngine;
use Itomig\iTop\Extension\AIBase\Exception\AIAuthException;
use Itomig\iTop\Extension\AIBase\Exception\AIContextWindowException;
use Itomig\iTop\Extension\AIBase\Exception\AINetworkException;
use Itomig\iTop\Extension\AIBase\Exception\AIRateLimitException;
use Itomig\iTop\Extension\AIBase\Exception\AIResponseException;
use Itomig\iTop\Extension\AIBase\Request\Decision\ChoiceQuestion;
use Itomig\iTop\Extension\AIBase\Request\Decision\NoulCriteria;
use Itomig\iTop\Extension\AIBase\Request\Decision\NoulQuestion;
use Itomig\iTop\Extension\AIBase\Request\Decision\ScoreQuestion;
use Itomig\iTop\Extension\AIBase\Request\DecisionRequest;
use Itomig\iTop\Extension\AIBase\Result\Decision\ChoiceAnswer;
use Itomig\iTop\Extension\AIBase\Result\Decision\NoulAnswer;
use Itomig\iTop\Extension\AIBase\Result\Decision\ScoreAnswer;
use Itomig\iTop\Extension\AIBase\Service\DecisionService;

/**
 * Runs DecisionService, the Jev engine, LLPhant and the real HTTP client against a local fake provider.
 * No API key or network access is needed, except for the optional live test.
 */
class DecisionIntegrationTest extends ItopTestCase
{
	/** @var resource|null */
	private static $oServer = null;
	private static string $sServerUrl;
	private static string $sRequestLog;

	protected function setUp(): void
	{
		parent::setUp();
		$this->RequireOnceItopFile('/env-production/itomig-ai-base/vendor/autoload.php');
		if (self::$oServer === null) {
			self::StartServer();
		}
		file_put_contents(self::$sRequestLog, '');
	}

	public static function tearDownAfterClass(): void
	{
		if (self::$oServer !== null) {
			proc_terminate(self::$oServer);
			proc_close(self::$oServer);
			self::$oServer = null;
			unlink(self::$sRequestLog);
		}
		parent::tearDownAfterClass();
	}

	public function testMixedQuestionsMakeARoundTrip(): void
	{
		$oResponse = $this->CreateService(self::$sServerUrl.'/ok')->Decide(new DecisionRequest(
			['title' => 'Charged twice'],
			[
				'urgent' => new NoulQuestion('Is it urgent?', new NoulCriteria('Blocking', 'Can wait')),
				'category' => new ChoiceQuestion('Category?', ['billing' => 'Payments', 'support' => 'Help']),
				'severity' => new ScoreQuestion('Severity?', ['Low', 'High']),
			]
		));

		static::assertEquals(new NoulAnswer(0.9), $oResponse->aAnswers['urgent']);
		static::assertEquals(
			new ChoiceAnswer('billing', ['billing' => 0.5, 'support' => 0.5], 0.8),
			$oResponse->aAnswers['category']
		);
		static::assertEquals(new ScoreAnswer(0.5, ['Low', 'High'], [0.5, 0.5], 0.7), $oResponse->aAnswers['severity']);
		static::assertSame('127.0.0.1', $oResponse->aMetadata['provider']);
		static::assertSame('test-model', $oResponse->aMetadata['model']);
		static::assertSame(['input_tokens' => 12, 'output_tokens' => 3], $oResponse->aMetadata['usage']);

		$aRequest = $this->GetReceivedRequests()[0];
		static::assertSame('POST', $aRequest['method']);
		static::assertSame('Bearer secret-key', $aRequest['authorization']);
		static::assertSame('test-model', $aRequest['body']['model']);
		static::assertSame('{"title":"Charged twice"}', $aRequest['body']['state']);
		static::assertSame(['urgent', 'category', 'severity'], array_keys($aRequest['body']['questions']));
		static::assertSame(['true' => 'Blocking', 'false' => 'Can wait'], $aRequest['body']['questions']['urgent']['criteria']);
		static::assertSame(['billing' => 'Payments', 'support' => 'Help'], $aRequest['body']['questions']['category']['criteria']);
	}

	/**
	 * @dataProvider TypedHelperProvider
	 */
	public function testTypedHelpersReturnTheMatchingAnswer(string $sMethod, string $sType, \Closure $oQuestionFactory, string $sAnswerClass): void
	{
		$oRequest = new DecisionRequest('state', ['q' => $oQuestionFactory()]);

		$oAnswer = $this->CreateService(self::$sServerUrl.'/ok')->$sMethod($oRequest, 'q');

		static::assertInstanceOf($sAnswerClass, $oAnswer);
		static::assertSame($sType, $this->GetReceivedRequests()[0]['body']['questions']['q']['type']);
	}

	public function TypedHelperProvider(): array
	{
		// Factories, because the extension classes are not autoloadable yet when providers run
		return [
			'noul' => ['DecideNoul', 'noul', static fn () => new NoulQuestion('i'), NoulAnswer::class],
			'choice' => ['DecideChoice', 'choice', static fn () => new ChoiceQuestion('i', ['a' => 'A', 'b' => 'B']), ChoiceAnswer::class],
			'score' => ['DecideScore', 'score', static fn () => new ScoreQuestion('i', ['Low', 'High']), ScoreAnswer::class],
		];
	}

	/**
	 * @dataProvider EndpointProvider
	 */
	public function testConfiguredUrlReachesTheSystemOneEndpoint(string $sSuffix): void
	{
		$this->DecideOneNoul(self::$sServerUrl.'/ok'.$sSuffix);

		static::assertSame('/ok/v1/systemone', $this->GetReceivedRequests()[0]['path']);
	}

	public function EndpointProvider(): array
	{
		return [
			'base URL' => [''],
			'trailing slash' => ['/'],
			'version URL' => ['/v1'],
			'full endpoint' => ['/v1/systemone'],
		];
	}

	/**
	 * @dataProvider HttpErrorProvider
	 */
	public function testHttpErrorsBecomeTypedExceptions(string $sScenario, string $sException, int $iStatus): void
	{
		try {
			$this->DecideOneNoul(self::$sServerUrl.'/'.$sScenario);
			static::fail('An exception was expected');
		} catch (\Exception $e) {
			static::assertInstanceOf($sException, $e);
			static::assertSame($iStatus, $e->getCode());
		}
	}

	public function HttpErrorProvider(): array
	{
		return [
			'bad key' => ['http-401', AIAuthException::class, 401],
			'forbidden' => ['http-403', AIAuthException::class, 403],
			'payload too large' => ['http-413', AIContextWindowException::class, 413],
			'context overflow' => ['http-400-context', AIContextWindowException::class, 400],
			'other bad request' => ['http-400', AINetworkException::class, 400],
			'rate limit' => ['http-429', AIRateLimitException::class, 429],
			'server error' => ['http-500', AINetworkException::class, 500],
		];
	}

	public function testUnreachableProviderIsANetworkError(): void
	{
		$this->expectException(AINetworkException::class);

		$this->DecideOneNoul('http://127.0.0.1:'.self::FindFreePort());
	}

	/**
	 * @dataProvider InvalidResponseProvider
	 */
	public function testInvalidResponsesBecomeResponseExceptions(string $sScenario, string $sType = 'noul', string $sMessage = ''): void
	{
		$oQuestion = match ($sType) {
			'noul' => new NoulQuestion('i'),
			'choice' => new ChoiceQuestion('i', ['a' => 'A', 'b' => 'B']),
			'score' => new ScoreQuestion('i', ['Low', 'High']),
		};
		$this->expectException(AIResponseException::class);
		if ($sMessage !== '') {
			$this->expectExceptionMessage($sMessage);
		}

		$this->CreateService(self::$sServerUrl.'/'.$sScenario)->Decide(new DecisionRequest('state', ['q' => $oQuestion]));
	}

	public function InvalidResponseProvider(): array
	{
		return [
			'not JSON' => ['not-json'],
			'no answers' => ['no-answers'],
			'null value' => ['null-value'],
			'unknown answer type' => ['unknown-type'],
			'answer for another question' => ['wrong-id'],
			'answer of another type' => ['wrong-type'],
			'Noul out of range' => ['noul-out-of-range', 'noul', 'invalid Noul probability'],
			'Noul not finite' => ['noul-not-finite', 'noul', 'invalid Noul probability'],
			'option not requested' => ['choice-not-requested', 'choice', 'not requested'],
			'missing option probability' => ['choice-missing-probability', 'choice', 'do not match'],
			'probabilities of other options' => ['choice-other-options', 'choice', 'do not match'],
			'non numeric probability' => ['choice-text-probability', 'choice', 'invalid probability'],
			'Choice confidence out of range' => ['choice-bad-confidence', 'choice', 'invalid confidence'],
			'score above the last level' => ['score-out-of-range', 'score', 'invalid score'],
			'legend not matching levels' => ['score-wrong-legend', 'score', 'legend'],
			'level probability out of range' => ['score-bad-probability', 'score', 'invalid probability'],
			'Score confidence out of range' => ['score-bad-confidence', 'score', 'invalid confidence'],
		];
	}

	public function testInvalidQuestionIsRejectedBeforeAnyRequest(): void
	{
		try {
			$this->CreateService(self::$sServerUrl.'/ok')->Decide(new DecisionRequest('state', [
				'q' => new ChoiceQuestion('i', []),
			]));
			static::fail('An exception was expected');
		} catch (\InvalidArgumentException $e) {
			static::assertSame([], $this->GetReceivedRequests());
		}
	}

	/**
	 * Set JEV_API_KEY (and optionally JEV_URL) to check the contract with a real provider.
	 */
	public function testLiveProvider(): void
	{
		$sApiKey = (string) getenv('JEV_API_KEY');
		if ($sApiKey === '') {
			static::markTestSkipped('JEV_API_KEY is not set');
		}
		$oEngine = JevClassifierDecisionEngine::GetEngine(['api_key' => $sApiKey, 'url' => (string) getenv('JEV_URL')]);

		$oAnswer = (new DecisionService($oEngine))->DecideChoice(new DecisionRequest('My card was charged twice.', [
			'category' => new ChoiceQuestion(
				'Choose the category.',
				['billing' => 'Payment problems.', 'network' => 'Connectivity problems.']
			),
		]), 'category');

		static::assertSame('billing', $oAnswer->sChoice);
	}

	private function CreateService(string $sUrl): DecisionService
	{
		return new DecisionService(JevClassifierDecisionEngine::GetEngine([
			'api_key' => 'secret-key',
			'url' => $sUrl,
			'model' => 'test-model',
		]));
	}

	private function DecideOneNoul(string $sUrl): void
	{
		$this->CreateService($sUrl)->DecideNoul(new DecisionRequest('state', ['q' => new NoulQuestion('i')]), 'q');
	}

	private function GetReceivedRequests(): array
	{
		return array_map(
			static fn (string $sLine) => json_decode($sLine, true),
			file(self::$sRequestLog, FILE_IGNORE_NEW_LINES)
		);
	}

	private static function FindFreePort(): int
	{
		$oSocket = stream_socket_server('tcp://127.0.0.1:0');
		$sName = stream_socket_get_name($oSocket, false);
		fclose($oSocket);

		return (int) substr($sName, strrpos($sName, ':') + 1);
	}

	private static function StartServer(): void
	{
		$iPort = self::FindFreePort();
		self::$sRequestLog = tempnam(sys_get_temp_dir(), 'decision');
		self::$sServerUrl = 'http://127.0.0.1:'.$iPort;
		self::$oServer = proc_open(
			[PHP_BINARY, '-S', '127.0.0.1:'.$iPort, __DIR__.'/decision-server-router.php'],
			[1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
			$aPipes,
			null,
			array_merge(getenv(), ['DECISION_REQUEST_LOG' => self::$sRequestLog])
		);

		for ($i = 0; $i < 100; $i++) {
			$oConnection = @fsockopen('127.0.0.1', $iPort);
			if ($oConnection !== false) {
				fclose($oConnection);

				return;
			}
			usleep(50000);
		}
		static::fail('The fake decision provider did not start');
	}
}
