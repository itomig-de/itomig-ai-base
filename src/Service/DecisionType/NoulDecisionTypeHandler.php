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
use Itomig\iTop\Extension\AIBase\Request\Decision\NoulQuestion;
use Itomig\iTop\Extension\AIBase\Result\Decision\DecisionAnswer;
use Itomig\iTop\Extension\AIBase\Result\Decision\NoulAnswer;

final class NoulDecisionTypeHandler extends AbstractDecisionTypeHandler
{
	public function GetQuestionClass(): string
	{
		return NoulQuestion::class;
	}

	public function ValidateQuestion(DecisionQuestion $oQuestion): void
	{
		// The NoulQuestion constructor already enforces the whole definition
	}

	public function ValidateAnswer(DecisionQuestion $oQuestion, DecisionAnswer $oAnswer): void
	{
		if (!($oAnswer instanceof NoulAnswer)) {
			throw new AIResponseException('The decision provider returned an invalid Noul answer.');
		}
		$this->ValidateRange($oAnswer->fProbability, 0.0, 1.0, 'Noul probability');
	}
}
