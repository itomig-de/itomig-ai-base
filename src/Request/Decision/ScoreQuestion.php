<?php
/**
 * @copyright   Copyright (C) 2010-2026 Combodo SARL
 * @author      Amine Ait-Ali (Combodo)
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

declare(strict_types=1);

namespace Itomig\iTop\Extension\AIBase\Request\Decision;

/**
 * Asks to rate the state on a scale of ordered levels.
 */
final class ScoreQuestion extends DecisionQuestion
{
	/**
	 * @param array<array-key, mixed> $aCriteria List of level descriptions (strings), from the lowest to the highest
	 */
	public function __construct(
		string $sInstructions,
		public readonly array $aCriteria,
	) {
		parent::__construct($sInstructions);
	}
}
