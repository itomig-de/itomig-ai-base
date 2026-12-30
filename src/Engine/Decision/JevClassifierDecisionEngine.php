<?php
/**
 * @copyright   Copyright (C) 2010-2026 Combodo SARL
 * @author      Amine Ait-Ali (Combodo)
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

declare(strict_types=1);

namespace Itomig\iTop\Extension\AIBase\Engine\Decision;

use Itomig\iTop\Extension\AIBase\Exception\AIAuthException;
use Itomig\iTop\Extension\AIBase\Exception\AIContextWindowException;
use Itomig\iTop\Extension\AIBase\Exception\AIEngineException;
use Itomig\iTop\Extension\AIBase\Exception\AINetworkException;
use Itomig\iTop\Extension\AIBase\Exception\AIRateLimitException;
use Itomig\iTop\Extension\AIBase\Exception\AIResponseException;
use Itomig\iTop\Extension\AIBase\Request\Decision\ChoiceQuestion;
use Itomig\iTop\Extension\AIBase\Request\Decision\DecisionQuestion;
use Itomig\iTop\Extension\AIBase\Request\Decision\NoulQuestion;
use Itomig\iTop\Extension\AIBase\Request\Decision\ScoreQuestion;
use Itomig\iTop\Extension\AIBase\Result\Decision\ChoiceAnswer;
use Itomig\iTop\Extension\AIBase\Result\Decision\DecisionAnswer;
use Itomig\iTop\Extension\AIBase\Result\Decision\NoulAnswer;
use Itomig\iTop\Extension\AIBase\Result\Decision\ScoreAnswer;
use LLPhant\Classification\Answer as JevAnswer;
use LLPhant\Classification\ChoiceAnswer as JevChoiceAnswer;
use LLPhant\Classification\ChoiceType;
use LLPhant\Classification\JevClassifier;
use LLPhant\Classification\JevConfig;
use LLPhant\Classification\NoulAnswer as JevNoulAnswer;
use LLPhant\Classification\NoulCriteria;
use LLPhant\Classification\NoulType;
use LLPhant\Classification\QuestionType;
use LLPhant\Classification\ScoreAnswer as JevScoreAnswer;
use LLPhant\Classification\ScoreType;
use LLPhant\Exception\HttpException;
use Psr\Http\Client\ClientExceptionInterface;

final class JevClassifierDecisionEngine extends GenericDecisionEngine
{
	private JevClassifier $oClassifier;

	public function __construct(JevClassifier $oClassifier, string $sModel, string $sUrl)
	{
		$vHost = parse_url($sUrl, PHP_URL_HOST);
		parent::__construct(is_string($vHost) && $vHost !== '' ? $vHost : 'Jev', $sModel);
		$this->oClassifier = $oClassifier;
	}

	public static function GetEngineName(): string
	{
		return 'JevClassifier';
	}

	public static function GetEngine(array $configuration): iAIDecisionEngineInterface
	{
		$sApiKey = trim((string) ($configuration['api_key'] ?? ''));
		$sUrl = trim((string) ($configuration['url'] ?? JevConfig::URL));
		$sModel = trim((string) ($configuration['model'] ?? JevConfig::LATEST));
		$sUrl = self::NormalizeEndpoint($sUrl === '' ? JevConfig::URL : $sUrl);
		$sModel = $sModel === '' ? JevConfig::LATEST : $sModel;

		$oClassifier = new JevClassifier(new JevConfig(
			apiKey: $sApiKey === '' ? null : $sApiKey,
			url: $sUrl,
			model: $sModel
		));

		return new self($oClassifier, $sModel, $sUrl);
	}

	protected function GetAnswers(string|array $mState, array $aQuestions): array
	{
		$sState = is_string($mState)
			? $mState
			: json_encode($mState, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		$aJevQuestions = [];
		foreach ($aQuestions as $sQuestionId => $oQuestion) {
			$aJevQuestions[$sQuestionId] = $this->ToJevQuestion($oQuestion);
		}

		try {
			$aJevAnswers = $this->oClassifier->askQuestions($sState, $aJevQuestions);
		} catch (HttpException $e) {
			throw $this->ClassifyHttpException($e);
		} catch (ClientExceptionInterface $e) {
			throw new AINetworkException('AI engine unreachable: '.$e->getMessage(), 0, $e);
		} catch (\Throwable $e) {
			// LLPhant does not validate the response body: bad JSON or missing fields surface as arbitrary errors
			throw new AIResponseException(
				'The decision provider returned an invalid response: '.$e->getMessage(),
				null,
				'',
				$e instanceof \Exception ? $e : null
			);
		}
		$aUsage = [];
		foreach ($aJevAnswers as $oAnswer) {
			$aUsage = [
				'input_tokens' => $oAnswer->inputTokens,
				'output_tokens' => $oAnswer->outputTokens,
			];
			break;
		}

		return [
			'answers' => array_map($this->FromJevAnswer(...), $aJevAnswers),
			'metadata' => ['usage' => $aUsage],
		];
	}

	private function ToJevQuestion(DecisionQuestion $oQuestion): QuestionType
	{
		return match (true) {
			$oQuestion instanceof NoulQuestion => new NoulType(
				$oQuestion->sInstructions,
				$oQuestion->oCriteria === null
					? null
					: new NoulCriteria($oQuestion->oCriteria->sTrue, $oQuestion->oCriteria->sFalse)
			),
			$oQuestion instanceof ChoiceQuestion => new ChoiceType($oQuestion->sInstructions, $oQuestion->aCriteria),
			$oQuestion instanceof ScoreQuestion => new ScoreType($oQuestion->sInstructions, $oQuestion->aCriteria),
			default => throw new \InvalidArgumentException('Unsupported Jev question type.'),
		};
	}

	private function FromJevAnswer(JevAnswer $oAnswer): DecisionAnswer
	{
		return match (true) {
			$oAnswer instanceof JevNoulAnswer => new NoulAnswer($oAnswer->score),
			$oAnswer instanceof JevChoiceAnswer => new ChoiceAnswer(
				$oAnswer->choice,
				$oAnswer->probabilities,
				$oAnswer->confidence
			),
			$oAnswer instanceof JevScoreAnswer => new ScoreAnswer(
				$oAnswer->score,
				$oAnswer->legend,
				$oAnswer->probabilities,
				$oAnswer->confidence
			),
			default => throw new AIResponseException('The decision provider returned an invalid answer.'),
		};
	}

	private function ClassifyHttpException(HttpException $e): AIEngineException
	{
		$sMessage = $e->getMessage();
		// LLPhant leaves the exception code at 0, the HTTP status is only available in the message
		$iStatus = preg_match('/^HTTP error Jev \((\d{3})\)/', $sMessage, $aMatches) === 1 ? (int) $aMatches[1] : 0;

		if ($iStatus === 429) {
			return new AIRateLimitException($sMessage, $iStatus, $e);
		}
		if ($iStatus === 401 || $iStatus === 403) {
			return new AIAuthException($sMessage, $iStatus, $e);
		}
		if ($iStatus === 413 || ($iStatus === 400 && preg_match('/context|token|maximum|too long|length/i', $sMessage) === 1)) {
			return new AIContextWindowException($sMessage, $iStatus, $e);
		}

		return new AINetworkException($sMessage, $iStatus, $e);
	}

	private static function NormalizeEndpoint(string $sUrl): string
	{
		$sUrl = rtrim($sUrl, '/');
		if (str_ends_with($sUrl, '/v1/systemone')) {
			return $sUrl;
		}
		if (str_ends_with($sUrl, '/v1')) {
			return $sUrl.'/systemone';
		}

		return $sUrl.'/v1/systemone';
	}
}
