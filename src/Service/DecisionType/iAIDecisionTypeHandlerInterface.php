<?php
/**
 * @copyright   Copyright (C) 2010-2026 Combodo SARL
 * @author      Amine Ait-Ali (Combodo)
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

declare(strict_types=1);

namespace Itomig\iTop\Extension\AIBase\Service\DecisionType;

use Itomig\iTop\Extension\AIBase\Request\Decision\DecisionQuestion;
use Itomig\iTop\Extension\AIBase\Result\Decision\DecisionAnswer;

interface iAIDecisionTypeHandlerInterface
{
	/**
	 * @return class-string<DecisionQuestion>
	 */
	public function GetQuestionClass(): string;

	public function ValidateQuestion(DecisionQuestion $oQuestion): void;

	public function ValidateAnswer(DecisionQuestion $oQuestion, DecisionAnswer $oAnswer): void;
}
