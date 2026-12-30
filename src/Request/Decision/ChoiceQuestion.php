<?php
/**
 * @copyright   Copyright (C) 2010-2026 Combodo SARL
 * @author      Amine Ait-Ali (Combodo)
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

declare(strict_types=1);

namespace Itomig\iTop\Extension\AIBase\Request\Decision;

/**
 * Asks to pick one option among several.
 */
final class ChoiceQuestion extends DecisionQuestion
{
	/**
	 * @param array<array-key, mixed> $aCriteria Option descriptions (strings), keyed by option name
	 */
	public function __construct(
		string $sInstructions,
		public readonly array $aCriteria,
	) {
		parent::__construct($sInstructions);
	}
}
