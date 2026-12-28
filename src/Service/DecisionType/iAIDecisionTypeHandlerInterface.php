<?php
/**
 * @copyright   Copyright (C) 2010-2026 Combodo SARL
 * @author      Amine Ait-Ali (Combodo)
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

declare(strict_types=1);

namespace Itomig\iTop\Extension\AIBase\Service\DecisionType;

use LLPhant\Classification\Answer;

interface iAIDecisionTypeHandlerInterface
{
	public function GetType(): string;

	/**
	 * @param array<string, mixed> $aQuestion
	 */
	public function ValidateQuestion(array $aQuestion): void;

	/**
	 * @param array<string, mixed> $aQuestion
	 */
	public function ValidateAnswer(array $aQuestion, Answer $oAnswer): void;
}
