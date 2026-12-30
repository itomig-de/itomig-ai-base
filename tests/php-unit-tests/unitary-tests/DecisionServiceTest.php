<?php
/**
 * @copyright   Copyright (C) 2010-2026 Combodo SARL
 * @author      Amine Ait-Ali (Combodo)
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Itomig\iTop\AiBase\Test;

use Combodo\iTop\Test\UnitTest\ItopTestCase;
use Itomig\iTop\Extension\AIBase\Engine\Decision\iAIDecisionEngineInterface;
use Itomig\iTop\Extension\AIBase\Exception\AIAuthException;
use Itomig\iTop\Extension\AIBase\Exception\AIContextWindowException;
use Itomig\iTop\Extension\AIBase\Exception\AINetworkException;
use Itomig\iTop\Extension\AIBase\Exception\AIRateLimitException;
use Itomig\iTop\Extension\AIBase\Exception\AIResponseException;
use Itomig\iTop\Extension\AIBase\Request\Decision\ChoiceQuestion;
use Itomig\iTop\Extension\AIBase\Request\Decision\DecisionQuestion;
use Itomig\iTop\Extension\AIBase\Request\Decision\NoulQuestion;
use Itomig\iTop\Extension\AIBase\Request\Decision\ScoreQuestion;
use Itomig\iTop\Extension\AIBase\Request\DecisionRequest;
use Itomig\iTop\Extension\AIBase\Result\Decision\ChoiceAnswer;
use Itomig\iTop\Extension\AIBase\Result\Decision\DecisionResponse;
use Itomig\iTop\Extension\AIBase\Result\Decision\NoulAnswer;
use Itomig\iTop\Extension\AIBase\Result\Decision\ScoreAnswer;
use Itomig\iTop\Extension\AIBase\Service\DecisionService;

/**
 * DecisionService against a fake engine: no HTTP, no API key.
 */
class DecisionServiceTest extends ItopTestCase
{
	/** @var array<int, array{level: string, message: string, channel: string, context: array}> */
	private array $aLogs = [];

	protected function setUp(): void
	{
		parent::setUp();
		$this->RequireOnceItopFile('/env-production/itomig-ai-base/vendor/autoload.php');

		$this->aLogs = [];
		$oFileLog = $this->createMock(\FileLog::class);
		foreach (['Error', 'Warning', 'Info', 'Ok', 'Debug', 'Trace'] as $sLevel) {
			$oFileLog->method($sLevel)->willReturnCallback(
				function ($sMessage, $sChannel = '', $aContext = []) use ($sLevel) {
					$this->aLogs[] = ['level' => $sLevel, 'message' => $sMessage, 'channel' => $sChannel, 'context' => $aContext];
				}
			);
		}
		$oConfig = $this->createMock(\Config::class);
		$oConfig->method('Get')->willReturnCallback(static fn ($sKey) => $sKey === 'log_level_min' ? 'Debug' : false);
		\IssueLog::MockStaticObjects($oFileLog, $oConfig);
	}

	protected function tearDown(): void
	{
		\IssueLog::MockStaticObjects(null);
		parent::tearDown();
	}

	/**
	 * @dataProvider InvalidRequestProvider
	 */
	public function testInvalidRequestsNeverReachTheEngine(\Closure $oRequestFactory, string $sMessage): void
	{
		$oEngine = $this->CreateEngine([]);

		try {
			(new DecisionService($oEngine))->Decide($oRequestFactory());
			static::fail('An exception was expected');
		} catch (\InvalidArgumentException $e) {
			static::assertStringContainsString($sMessage, $e->getMessage());
		}
		static::assertSame(0, $oEngine->iCalls);
		static::assertSame([], $this->aLogs);
	}

	public function InvalidRequestProvider(): array
	{
		// Factories, because the extension classes are not autoloadable yet when providers run
		$fQuestions = static fn (array $aQuestions) => new DecisionRequest('state', $aQuestions);
		$fNoul = static fn (string $sId) => $fQuestions([$sId => new NoulQuestion('i')]);
		$fChoice = static fn (array $aCriteria) => $fQuestions(['q' => new ChoiceQuestion('i', $aCriteria)]);
		$fScore = static fn (array $aCriteria) => $fQuestions(['q' => new ScoreQuestion('i', $aCriteria)]);
		$fState = static fn (string|array $mState) => new DecisionRequest($mState, ['q' => new NoulQuestion('i')]);

		return [
			'no questions' => [static fn () => $fQuestions([]), 'at least one question'],
			'empty ID' => [static fn () => $fNoul(''), 'non-empty ID'],
			'blank ID' => [static fn () => $fNoul('  '), 'non-empty ID'],
			'not a question' => [static fn () => $fQuestions(['q' => ['type' => 'noul']]), 'question definition'],
			'unsupported question class' => [
				static fn () => $fQuestions(['q' => new class ('i') extends DecisionQuestion {}]),
				'Unsupported decision question type',
			],
			'state with invalid UTF-8' => [static fn () => $fState("\xB1\x31"), 'JSON-serializable'],
			'state with INF' => [static fn () => $fState(['value' => INF]), 'JSON-serializable'],
			'Choice without options' => [static fn () => $fChoice([]), 'between 1 and 255'],
			'Choice with 256 options' => [static fn () => $fChoice(array_fill(0, 256, 'd')), 'between 1 and 255'],
			'Choice with blank option name' => [static fn () => $fChoice([' ' => 'd']), 'non-empty strings'],
			'Choice with blank description' => [static fn () => $fChoice(['a' => ' ']), 'non-empty strings'],
			'Choice with non string description' => [static fn () => $fChoice(['a' => 1]), 'non-empty strings'],
			'Score without levels' => [static fn () => $fScore([]), 'between 1 and 10'],
			'Score with 11 levels' => [static fn () => $fScore(array_fill(0, 11, 'd')), 'between 1 and 10'],
			'Score with named levels' => [static fn () => $fScore(['low' => 'd']), 'between 1 and 10'],
			'Score with blank level' => [static fn () => $fScore([' ']), 'non-empty strings'],
			'Score with non string level' => [static fn () => $fScore([1]), 'non-empty strings'],
		];
	}

	/**
	 * @dataProvider CriteriaLimitProvider
	 */
	public function testLargestCriteriaAreAccepted(string $sType, int $iCount): void
	{
		$aCriteria = array_fill(0, $iCount, 'd');
		$aProbabilities = array_fill(0, $iCount, 0);
		$aOverrides = $sType === 'choice'
			? ['sChoice' => '0', 'aProbabilities' => $aProbabilities]
			: ['aLegend' => $aCriteria, 'aProbabilities' => $aProbabilities];

		$this->AssertAnswerIsAccepted($this->CreateQuestion($sType, $aCriteria), $this->CreateAnswer($sType, $aOverrides));
	}

	public function CriteriaLimitProvider(): array
	{
		return [
			'255 options' => ['choice', 255],
			'10 levels' => ['score', 10],
		];
	}

	/**
	 * @dataProvider ResponseIdProvider
	 */
	public function testResponseIdsMustMatchTheQuestions(array $aReturnedIds): void
	{
		$aAnswers = [];
		foreach ($aReturnedIds as $sId) {
			$aAnswers[$sId] = new NoulAnswer(0.5);
		}
		$oService = new DecisionService($this->CreateEngine($aAnswers));

		$this->expectException(AIResponseException::class);
		$this->expectExceptionMessage('do not match the requested questions');

		$oService->Decide(new DecisionRequest('state', ['a' => new NoulQuestion('i'), 'b' => new NoulQuestion('i')]));
	}

	public function ResponseIdProvider(): array
	{
		return [
			'missing' => [['a']],
			'extra' => [['a', 'b', 'c']],
			'mismatched' => [['a', 'c']],
		];
	}

	/**
	 * @dataProvider IncorrectAnswerClassProvider
	 */
	public function testAnswerClassMustMatchTheQuestion(string $sQuestionType, ?string $sAnswerType, string $sMessage): void
	{
		$mAnswer = $sAnswerType === null ? 'not a DTO' : $this->CreateAnswer($sAnswerType);
		$oService = new DecisionService($this->CreateEngine(['q' => $mAnswer]));

		$this->expectException(AIResponseException::class);
		$this->expectExceptionMessage($sMessage);

		$oService->Decide(new DecisionRequest('state', ['q' => $this->CreateQuestion($sQuestionType)]));
	}

	public function IncorrectAnswerClassProvider(): array
	{
		return [
			'Choice for Noul' => ['noul', 'choice', 'invalid Noul answer'],
			'Score for Choice' => ['choice', 'score', 'invalid Choice answer'],
			'Noul for Score' => ['score', 'noul', 'invalid Score answer'],
			'not an answer' => ['noul', null, 'invalid answer'],
		];
	}

	/**
	 * @dataProvider InvalidAnswerProvider
	 */
	public function testInvalidAnswerValuesAreRejected(string $sType, array $aOverrides, string $sMessage): void
	{
		$oService = new DecisionService($this->CreateEngine(['q' => $this->CreateAnswer($sType, $aOverrides)]));

		$this->expectException(AIResponseException::class);
		$this->expectExceptionMessage($sMessage);

		$oService->Decide(new DecisionRequest('state', ['q' => $this->CreateQuestion($sType)]));
	}

	public function InvalidAnswerProvider(): array
	{
		$aCases = [
			'option not requested' => ['choice', ['sChoice' => 'c'], 'not requested'],
			'Choice missing probability' => ['choice', ['aProbabilities' => ['a' => 1]], 'do not match the criteria'],
			'Choice unexpected probability' => ['choice', ['aProbabilities' => ['a' => 1, 'b' => 0, 'c' => 0]], 'do not match the criteria'],
			'Choice probability of another option' => ['choice', ['aProbabilities' => ['a' => 1, 'c' => 0]], 'do not match the criteria'],
			'Score missing probability' => ['score', ['aProbabilities' => [0.5, 0.5]], 'do not match the criteria'],
			'Score unexpected probability' => ['score', ['aProbabilities' => [0, 0, 1, 0]], 'do not match the criteria'],
			'Score probability of another level' => ['score', ['aProbabilities' => [0 => 0, 1 => 0, 3 => 1]], 'do not match the criteria'],
			'legend missing level' => ['score', ['aLegend' => ['Low', 'Medium']], 'legend'],
			'legend extra level' => ['score', ['aLegend' => ['Low', 'Medium', 'High', 'Max']], 'legend'],
			'legend in another order' => ['score', ['aLegend' => ['High', 'Medium', 'Low']], 'legend'],
		];

		foreach (['below 0' => -0.1, 'above 1' => 1.1, 'NaN' => NAN, 'INF' => INF, '-INF' => -INF] as $sCase => $fValue) {
			$aCases["Noul probability $sCase"] = ['noul', ['fProbability' => $fValue], 'invalid Noul probability'];
			$aCases["Choice probability $sCase"] = ['choice', ['aProbabilities' => ['a' => $fValue, 'b' => 0]], 'invalid probability'];
			$aCases["Score probability $sCase"] = ['score', ['aProbabilities' => [$fValue, 0, 0]], 'invalid probability'];
			$aCases["Choice confidence $sCase"] = ['choice', ['fConfidence' => $fValue], 'invalid confidence'];
			$aCases["Score confidence $sCase"] = ['score', ['fConfidence' => $fValue], 'invalid confidence'];
		}
		foreach (['text' => '0.5', 'null' => null, 'boolean' => true] as $sCase => $mValue) {
			$aCases["Choice probability as $sCase"] = ['choice', ['aProbabilities' => ['a' => $mValue, 'b' => 0]], 'invalid probability'];
			$aCases["Score probability as $sCase"] = ['score', ['aProbabilities' => [$mValue, 0, 0]], 'invalid probability'];
		}
		foreach (['below first level' => -0.1, 'above last level' => 2.1, 'NaN' => NAN, 'INF' => INF, '-INF' => -INF] as $sCase => $fValue) {
			$aCases["score $sCase"] = ['score', ['fScore' => $fValue], 'invalid score'];
		}

		return $aCases;
	}

	/**
	 * @dataProvider BoundaryAnswerProvider
	 */
	public function testBoundaryAnswersAreAccepted(string $sType, array $aOverrides, ?array $aCriteria = null): void
	{
		$this->AssertAnswerIsAccepted($this->CreateQuestion($sType, $aCriteria), $this->CreateAnswer($sType, $aOverrides));
	}

	public function BoundaryAnswerProvider(): array
	{
		return [
			'Noul probability 0' => ['noul', ['fProbability' => 0]],
			'Noul probability 1' => ['noul', ['fProbability' => 1]],
			'Choice probabilities 0 and 1, confidence 0' => ['choice', ['aProbabilities' => ['a' => 1, 'b' => 0], 'fConfidence' => 0]],
			'Choice confidence 1' => ['choice', ['fConfidence' => 1]],
			'single option Choice' => ['choice', ['aProbabilities' => ['a' => 1]], ['a' => 'A']],
			'minimum score, confidence 0' => ['score', ['fScore' => 0, 'aProbabilities' => [1, 0, 0], 'fConfidence' => 0]],
			'maximum score, confidence 1' => ['score', ['fScore' => 2, 'aProbabilities' => [0, 0, 1], 'fConfidence' => 1]],
			'fractional score' => ['score', ['fScore' => 1.37]],
			'single level Score' => ['score', ['fScore' => 0, 'aLegend' => ['Only'], 'aProbabilities' => [1]], ['Only']],
		];
	}

	public function testMixedRequestMakesOneEngineCallAndAcceptsAnyAnswerOrder(): void
	{
		$aAnswers = $this->CreateMixedAnswers();
		$aMetadata = ['provider' => 'fake', 'model' => 'm', 'usage' => ['input_tokens' => 12, 'output_tokens' => 3]];
		$oEngine = $this->CreateEngine(array_reverse($aAnswers, true), $aMetadata);

		$oResponse = (new DecisionService($oEngine))->Decide($this->CreateMixedRequest());

		static::assertSame(1, $oEngine->iCalls);
		static::assertEquals($aAnswers, $oResponse->aAnswers);
		static::assertSame($aMetadata, $oResponse->aMetadata);
	}

	/**
	 * @dataProvider TypedHelperProvider
	 */
	public function testTypedHelpersReturnTheRequestedAnswer(string $sMethod, string $sId): void
	{
		$aAnswers = $this->CreateMixedAnswers();
		$oEngine = $this->CreateEngine($aAnswers);

		$oAnswer = (new DecisionService($oEngine))->$sMethod($this->CreateMixedRequest(), $sId);

		static::assertSame($aAnswers[$sId], $oAnswer);
		static::assertSame(1, $oEngine->iCalls);
	}

	public function TypedHelperProvider(): array
	{
		return [
			'Noul' => ['DecideNoul', 'urgent'],
			'Choice' => ['DecideChoice', 'category'],
			'Score' => ['DecideScore', 'severity'],
		];
	}

	/**
	 * @dataProvider RejectedHelperCallProvider
	 */
	public function testTypedHelpersRejectMissingIdsAndOtherQuestionTypes(string $sMethod, string $sId): void
	{
		$oEngine = $this->CreateEngine($this->CreateMixedAnswers());

		try {
			(new DecisionService($oEngine))->$sMethod($this->CreateMixedRequest(), $sId);
			static::fail('An exception was expected');
		} catch (\InvalidArgumentException $e) {
			static::assertSame(0, $oEngine->iCalls);
		}
	}

	public function RejectedHelperCallProvider(): array
	{
		return [
			'Noul, missing ID' => ['DecideNoul', 'unknown'],
			'Noul on a Choice question' => ['DecideNoul', 'category'],
			'Choice, missing ID' => ['DecideChoice', 'unknown'],
			'Choice on a Score question' => ['DecideChoice', 'severity'],
			'Score, missing ID' => ['DecideScore', 'unknown'],
			'Score on a Noul question' => ['DecideScore', 'urgent'],
		];
	}

	/**
	 * @dataProvider EngineExceptionProvider
	 */
	public function testEngineExceptionsArePropagatedAndLoggedOnce(string $sClass): void
	{
		$oException = new $sClass('SECRET provider body');
		$oService = new DecisionService($this->CreateEngine($oException));

		try {
			$oService->Decide($this->CreateMixedRequest());
			static::fail('An exception was expected');
		} catch (\Exception $e) {
			static::assertSame($oException, $e);
		}

		$this->AssertSingleLog('Error', ['exception' => $sClass]);
	}

	public function EngineExceptionProvider(): array
	{
		return [
			'authentication' => [AIAuthException::class],
			'network' => [AINetworkException::class],
			'rate limit' => [AIRateLimitException::class],
			'context window' => [AIContextWindowException::class],
			'response' => [AIResponseException::class],
			'unexpected' => [\RuntimeException::class],
		];
	}

	public function testInvalidResponseIsLoggedOnceWithItsReason(): void
	{
		$oService = new DecisionService($this->CreateEngine(['SECRET-id' => new ChoiceAnswer('SECRET', [], 1)]));

		try {
			$oService->Decide(new DecisionRequest('SECRET', ['SECRET-id' => new ChoiceQuestion('SECRET', ['a' => 'SECRET'])]));
			static::fail('An exception was expected');
		} catch (AIResponseException $e) {
			$this->AssertSingleLog('Error', ['reason' => $e->getMessage()]);
		}
	}

	public function testSuccessIsNotLogged(): void
	{
		$oService = new DecisionService($this->CreateEngine($this->CreateMixedAnswers()));

		$oService->Decide($this->CreateMixedRequest());

		static::assertSame([], $this->aLogs);
	}

	private function AssertSingleLog(string $sLevel, array $aExpectedContext): void
	{
		static::assertCount(1, $this->aLogs);
		static::assertSame($sLevel, $this->aLogs[0]['level']);
		static::assertSame('itomig-ai-base', $this->aLogs[0]['channel']);
		foreach ($aExpectedContext as $sKey => $mValue) {
			static::assertSame($mValue, $this->aLogs[0]['context'][$sKey]);
		}
		static::assertStringNotContainsString('SECRET', var_export($this->aLogs[0], true));
	}

	private function AssertAnswerIsAccepted(DecisionQuestion $oQuestion, object $oAnswer): void
	{
		$oService = new DecisionService($this->CreateEngine(['q' => $oAnswer]));

		$oResponse = $oService->Decide(new DecisionRequest('state', ['q' => $oQuestion]));

		static::assertSame($oAnswer, $oResponse->aAnswers['q']);
	}

	private function CreateQuestion(string $sType, ?array $aCriteria = null): DecisionQuestion
	{
		return match ($sType) {
			'noul' => new NoulQuestion('i'),
			'choice' => new ChoiceQuestion('i', $aCriteria ?? ['a' => 'A', 'b' => 'B']),
			'score' => new ScoreQuestion('i', $aCriteria ?? ['Low', 'Medium', 'High']),
		};
	}

	/**
	 * @param array $aOverrides Constructor arguments replacing those of a valid answer
	 */
	private function CreateAnswer(string $sType, array $aOverrides = []): object
	{
		[$sClass, $aArguments] = match ($sType) {
			'noul' => [NoulAnswer::class, ['fProbability' => 0.9]],
			'choice' => [ChoiceAnswer::class, ['sChoice' => 'a', 'aProbabilities' => ['a' => 0.7, 'b' => 0.3], 'fConfidence' => 0.4]],
			'score' => [ScoreAnswer::class, [
				'fScore' => 1.5,
				'aLegend' => ['Low', 'Medium', 'High'],
				'aProbabilities' => [0.1, 0.3, 0.6],
				'fConfidence' => 0.5,
			]],
		};

		return new $sClass(...array_merge($aArguments, $aOverrides));
	}

	private function CreateMixedRequest(): DecisionRequest
	{
		return new DecisionRequest(['title' => 'Charged twice'], [
			'urgent' => $this->CreateQuestion('noul'),
			'category' => $this->CreateQuestion('choice'),
			'severity' => $this->CreateQuestion('score'),
		]);
	}

	private function CreateMixedAnswers(): array
	{
		return [
			'urgent' => $this->CreateAnswer('noul'),
			'category' => $this->CreateAnswer('choice'),
			'severity' => $this->CreateAnswer('score'),
		];
	}

	/**
	 * @param array|\Throwable $mResult Answers keyed by question ID, or the exception to throw
	 */
	private function CreateEngine(array|\Throwable $mResult, array $aMetadata = []): iAIDecisionEngineInterface
	{
		return new class ($mResult, $aMetadata) implements iAIDecisionEngineInterface {
			public int $iCalls = 0;

			public function __construct(private array|\Throwable $mResult, private array $aMetadata)
			{
			}

			public static function GetEngineName(): string
			{
				return 'Fake';
			}

			public static function GetEngine(array $configuration): iAIDecisionEngineInterface
			{
				throw new \LogicException('Not used by these tests');
			}

			public function Decide(DecisionRequest $oRequest): DecisionResponse
			{
				$this->iCalls++;
				if ($this->mResult instanceof \Throwable) {
					throw $this->mResult;
				}

				return new DecisionResponse($this->mResult, $this->aMetadata);
			}
		};
	}
}
