<?php
/**
 * @copyright   Copyright (C) 2010-2026 Combodo SARL
 * @author      Amine Ait-Ali (Combodo)
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

declare(strict_types=1);

namespace Itomig\iTop\Extension\AIBase\Result\Decision;

final class ChoiceAnswer extends DecisionAnswer
{
	/**
	 * @param string $sChoice Name of the selected option
	 * @param array<array-key, float> $aProbabilities Probabilities, keyed by option name
	 */
	public function __construct(
		public readonly string $sChoice,
		public readonly array $aProbabilities,
		public readonly float $fConfidence,
	) {
	}
}
