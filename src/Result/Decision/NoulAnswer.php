<?php
/**
 * @copyright   Copyright (C) 2010-2026 Combodo SARL
 * @author      Amine Ait-Ali (Combodo)
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

declare(strict_types=1);

namespace Itomig\iTop\Extension\AIBase\Result\Decision;

final class NoulAnswer extends DecisionAnswer
{
	/**
	 * @param float $fProbability Probability, between 0 and 1, that the statement is true
	 */
	public function __construct(
		public readonly float $fProbability,
	) {
	}
}
