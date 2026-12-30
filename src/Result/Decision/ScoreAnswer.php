<?php
/**
 * @copyright   Copyright (C) 2010-2026 Combodo SARL
 * @author      Amine Ait-Ali (Combodo)
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

declare(strict_types=1);

namespace Itomig\iTop\Extension\AIBase\Result\Decision;

final class ScoreAnswer extends DecisionAnswer
{
	/**
	 * @param array<array-key, string> $aLegend Level descriptions, keyed by level
	 * @param array<array-key, float> $aProbabilities Probabilities, keyed by level
	 */
	public function __construct(
		public readonly float $fScore,
		public readonly array $aLegend,
		public readonly array $aProbabilities,
		public readonly float $fConfidence,
	) {
	}
}
