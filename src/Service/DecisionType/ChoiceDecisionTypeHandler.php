<?php
/**
 * @copyright   Copyright (C) 2010-2026 Combodo SARL
 * @author      Amine Ait-Ali (Combodo)
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

declare(strict_types=1);

namespace Itomig\iTop\Extension\AIBase\Service\DecisionType;

use Itomig\iTop\Extension\AIBase\Exception\AIResponseException;
use Itomig\iTop\Extension\AIBase\Request\Decision\ChoiceQuestion;
use Itomig\iTop\Extension\AIBase\Request\Decision\DecisionQuestion;
use Itomig\iTop\Extension\AIBase\Result\Decision\ChoiceAnswer;
use Itomig\iTop\Extension\AIBase\Result\Decision\DecisionAnswer;

final class ChoiceDecisionTypeHandler extends AbstractDecisionTypeHandler
{
	public function GetQuestionClass(): string
	{
		return ChoiceQuestion::class;
	}

	public function ValidateQuestion(DecisionQuestion $oQuestion): void
	{
		if (!($oQuestion instanceof ChoiceQuestion)) {
			throw new \InvalidArgumentException('A Choice question was expected.');
		}
		if ($oQuestion->aCriteria === [] || count($oQuestion->aCriteria) > 255) {
			throw new \InvalidArgumentException('Choice criteria must contain between 1 and 255 options.');
		}

		foreach ($oQuestion->aCriteria as $sOption => $sDescription) {
			if (trim((string) $sOption) === '' || !is_string($sDescription) || trim($sDescription) === '') {
				throw new \InvalidArgumentException('Choice option names and descriptions must be non-empty strings.');
			}
		}
	}

	public function ValidateAnswer(DecisionQuestion $oQuestion, DecisionAnswer $oAnswer): void
	{
		if (!($oQuestion instanceof ChoiceQuestion) || !($oAnswer instanceof ChoiceAnswer)) {
			throw new AIResponseException('The decision provider returned an invalid Choice answer.');
		}
		if (!array_key_exists($oAnswer->sChoice, $oQuestion->aCriteria)) {
			throw new AIResponseException('The decision provider selected an option that was not requested.');
		}
		$this->ValidateProbabilities($oAnswer->aProbabilities, $oQuestion->aCriteria);
		$this->ValidateRange($oAnswer->fConfidence, 0.0, 1.0, 'confidence');
	}
}
