<?php
/**
 * @copyright   Copyright (C) 2010-2026 Combodo SARL
 * @author      Amine Ait-Ali (Combodo)
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Itomig\iTop\Extension\AIBase\Service;

use IssueLog;
use Itomig\iTop\Extension\AIBase\Exception\AIResponseException;
use Itomig\iTop\Extension\AIBase\Engine\Decision\iAIDecisionEngineInterface;
use Itomig\iTop\Extension\AIBase\Helper\AIBaseHelper;
use Itomig\iTop\Extension\AIBase\Request\Decision\ChoiceQuestion;
use Itomig\iTop\Extension\AIBase\Request\Decision\DecisionQuestion;
use Itomig\iTop\Extension\AIBase\Request\Decision\NoulQuestion;
use Itomig\iTop\Extension\AIBase\Request\Decision\ScoreQuestion;
use Itomig\iTop\Extension\AIBase\Request\DecisionRequest;
use Itomig\iTop\Extension\AIBase\Result\Decision\ChoiceAnswer;
use Itomig\iTop\Extension\AIBase\Result\Decision\DecisionAnswer;
use Itomig\iTop\Extension\AIBase\Result\Decision\DecisionResponse;
use Itomig\iTop\Extension\AIBase\Result\Decision\NoulAnswer;
use Itomig\iTop\Extension\AIBase\Result\Decision\ScoreAnswer;
use Itomig\iTop\Extension\AIBase\Service\DecisionType\ChoiceDecisionTypeHandler;
use Itomig\iTop\Extension\AIBase\Service\DecisionType\iAIDecisionTypeHandlerInterface;
use Itomig\iTop\Extension\AIBase\Service\DecisionType\NoulDecisionTypeHandler;
use Itomig\iTop\Extension\AIBase\Service\DecisionType\ScoreDecisionTypeHandler;

class DecisionService implements iAIBaseServiceInterface
{
	private iAIDecisionEngineInterface $oDecisionEngine;

	/**
	 * @var array<class-string<DecisionQuestion>, iAIDecisionTypeHandlerInterface> Keyed by question class
	 */
	private array $aDecisionTypeHandlers;

	public function __construct(iAIDecisionEngineInterface $oDecisionEngine)
	{
		$this->oDecisionEngine = $oDecisionEngine;
		$this->aDecisionTypeHandlers = [];
		foreach ([
			new NoulDecisionTypeHandler(),
			new ChoiceDecisionTypeHandler(),
			new ScoreDecisionTypeHandler(),
		] as $oHandler) {
			$this->aDecisionTypeHandlers[$oHandler->GetQuestionClass()] = $oHandler;
		}
	}

	public function Decide(DecisionRequest $oRequest): DecisionResponse
	{
		$aQuestions = $this->ValidateRequest($oRequest);

		return $this->ExecuteDecision($oRequest, $aQuestions);
	}

	public function DecideNoul(DecisionRequest $oRequest, string $sQuestionId): NoulAnswer
	{
		$oAnswer = $this->GetAnswerOfType($oRequest, $sQuestionId, NoulQuestion::class);
		if (!($oAnswer instanceof NoulAnswer)) {
			throw new AIResponseException('The decision response does not contain a Noul answer.');
		}

		return $oAnswer;
	}

	public function DecideChoice(DecisionRequest $oRequest, string $sQuestionId): ChoiceAnswer
	{
		$oAnswer = $this->GetAnswerOfType($oRequest, $sQuestionId, ChoiceQuestion::class);
		if (!($oAnswer instanceof ChoiceAnswer)) {
			throw new AIResponseException('The decision response does not contain a Choice answer.');
		}

		return $oAnswer;
	}

	public function DecideScore(DecisionRequest $oRequest, string $sQuestionId): ScoreAnswer
	{
		$oAnswer = $this->GetAnswerOfType($oRequest, $sQuestionId, ScoreQuestion::class);
		if (!($oAnswer instanceof ScoreAnswer)) {
			throw new AIResponseException('The decision response does not contain a Score answer.');
		}

		return $oAnswer;
	}

	/**
	 * @return array<array-key, DecisionQuestion>
	 */
	private function ValidateRequest(DecisionRequest $oRequest): array
	{
		try {
			json_encode($oRequest->mState, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		} catch (\JsonException $oException) {
			throw new \InvalidArgumentException('Decision state must be JSON-serializable.', 0, $oException);
		}

		if ($oRequest->aQuestions === []) {
			throw new \InvalidArgumentException('A decision request must contain at least one question.');
		}

		$aQuestions = [];
		foreach ($oRequest->aQuestions as $sQuestionId => $oQuestion) {
			$sQuestionId = (string) $sQuestionId;
			if (trim($sQuestionId) === '' || !($oQuestion instanceof DecisionQuestion)) {
				throw new \InvalidArgumentException('Decision questions must have a non-empty ID and a question definition.');
			}

			$oHandler = $this->aDecisionTypeHandlers[$oQuestion::class] ?? null;
			if (!($oHandler instanceof iAIDecisionTypeHandlerInterface)) {
				throw new \InvalidArgumentException('Unsupported decision question type.');
			}
			$oHandler->ValidateQuestion($oQuestion);
			$aQuestions[$sQuestionId] = $oQuestion;
		}

		return $aQuestions;
	}

	/**
	 * @param array<array-key, DecisionQuestion> $aQuestions
	 */
	private function ExecuteDecision(DecisionRequest $oRequest, array $aQuestions): DecisionResponse
	{
		try {
			$oEngineResponse = $this->oDecisionEngine->Decide($oRequest);
		} catch (\Throwable $e) {
			// The exception message is left out: it may quote the provider's response body
			IssueLog::Error(
				__METHOD__.': Decision engine call failed.',
				AIBaseHelper::MODULE_CODE,
				$this->GetLogContext($aQuestions) + ['exception' => get_class($e), 'code' => $e->getCode()]
			);
			throw $e;
		}

		try {
			$this->ValidateResponse($aQuestions, $oEngineResponse);
		} catch (AIResponseException $e) {
			// The reason is logged, so validation messages must never quote request or answer contents
			IssueLog::Error(
				__METHOD__.': Invalid decision provider response.',
				AIBaseHelper::MODULE_CODE,
				$this->GetLogContext($aQuestions)
					+ array_intersect_key($oEngineResponse->aMetadata, ['provider' => true, 'model' => true])
					+ ['reason' => $e->getMessage()]
			);
			throw $e;
		}

		return $oEngineResponse;
	}

	/**
	 * Diagnostics that are safe to log: no state, question or answer contents.
	 *
	 * @param array<array-key, DecisionQuestion> $aQuestions
	 * @return array<string, mixed>
	 */
	private function GetLogContext(array $aQuestions): array
	{
		return [
			'engine' => $this->oDecisionEngine::GetEngineName(),
			'question_types' => array_count_values(array_map(
				static fn (DecisionQuestion $oQuestion) => substr(strrchr($oQuestion::class, '\\'), 1),
				array_values($aQuestions)
			)),
		];
	}

	/**
	 * @param array<array-key, DecisionQuestion> $aQuestions
	 *
	 * @throws AIResponseException
	 */
	private function ValidateResponse(array $aQuestions, DecisionResponse $oEngineResponse): void
	{
		$aExpectedIds = array_keys($aQuestions);
		$aEngineAnswers = $oEngineResponse->aAnswers;
		if (count($aEngineAnswers) !== count($aExpectedIds)
			|| array_diff($aExpectedIds, array_keys($aEngineAnswers)) !== []
			|| array_diff(array_keys($aEngineAnswers), $aExpectedIds) !== []) {
			throw new AIResponseException('The decision provider returned answers that do not match the requested questions.');
		}

		foreach ($aQuestions as $sQuestionId => $oQuestion) {
			$oAnswer = $aEngineAnswers[$sQuestionId] ?? null;
			if (!($oAnswer instanceof DecisionAnswer)) {
				throw new AIResponseException('The decision provider returned an invalid answer.');
			}

			$oHandler = $this->aDecisionTypeHandlers[$oQuestion::class];
			$oHandler->ValidateAnswer($oQuestion, $oAnswer);
		}
	}

	/**
	 * @param class-string<DecisionQuestion> $sExpectedClass
	 */
	private function GetAnswerOfType(
		DecisionRequest $oRequest,
		string $sQuestionId,
		string $sExpectedClass
	): DecisionAnswer {
		$aQuestions = $this->ValidateRequest($oRequest);
		if (!isset($aQuestions[$sQuestionId]) || !($aQuestions[$sQuestionId] instanceof $sExpectedClass)) {
			throw new \InvalidArgumentException("Question '$sQuestionId' is not of type '$sExpectedClass'.");
		}

		return $this->ExecuteDecision($oRequest, $aQuestions)->aAnswers[$sQuestionId];
	}
}
