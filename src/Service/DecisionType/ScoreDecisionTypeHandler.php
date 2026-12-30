<?php
/**
 * @copyright   Copyright (C) 2010-2026 Combodo SARL
 * @author      Amine Ait-Ali (Combodo)
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

declare(strict_types=1);

namespace Itomig\iTop\Extension\AIBase\Service\DecisionType;

use Itomig\iTop\Extension\AIBase\Exception\AIResponseException;
use Itomig\iTop\Extension\AIBase\Request\Decision\DecisionQuestion;
use Itomig\iTop\Extension\AIBase\Request\Decision\ScoreQuestion;
use Itomig\iTop\Extension\AIBase\Result\Decision\DecisionAnswer;
use Itomig\iTop\Extension\AIBase\Result\Decision\ScoreAnswer;

final class ScoreDecisionTypeHandler extends AbstractDecisionTypeHandler
{
	public function GetQuestionClass(): string
	{
		return ScoreQuestion::class;
	}

	public function ValidateQuestion(DecisionQuestion $oQuestion): void
	{
		if (!($oQuestion instanceof ScoreQuestion)) {
			throw new \InvalidArgumentException('A Score question was expected.');
		}
		$aCriteria = $oQuestion->aCriteria;
		if (!array_is_list($aCriteria) || $aCriteria === [] || count($aCriteria) > 10) {
			throw new \InvalidArgumentException('Score criteria must contain between 1 and 10 ordered levels.');
		}

		foreach ($aCriteria as $sDescription) {
			if (!is_string($sDescription) || trim($sDescription) === '') {
				throw new \InvalidArgumentException('Score level descriptions must be non-empty strings.');
			}
		}
	}

	public function ValidateAnswer(DecisionQuestion $oQuestion, DecisionAnswer $oAnswer): void
	{
		if (!($oQuestion instanceof ScoreQuestion) || !($oAnswer instanceof ScoreAnswer)) {
			throw new AIResponseException('The decision provider returned an invalid Score answer.');
		}
		// Levels are numbered from 0, the score is a position between the first and the last one
		$this->ValidateRange($oAnswer->fScore, 0.0, count($oQuestion->aCriteria) - 1, 'score');

		if (count($oAnswer->aLegend) !== count($oQuestion->aCriteria)) {
			throw new AIResponseException('The decision provider returned a legend that does not match the criteria.');
		}
		foreach ($oQuestion->aCriteria as $iLevel => $sDescription) {
			if (($oAnswer->aLegend[$iLevel] ?? null) !== $sDescription) {
				throw new AIResponseException('The decision provider returned a legend that does not match the criteria.');
			}
		}

		$this->ValidateProbabilities($oAnswer->aProbabilities, $oQuestion->aCriteria);
		$this->ValidateRange($oAnswer->fConfidence, 0.0, 1.0, 'confidence');
	}
}
