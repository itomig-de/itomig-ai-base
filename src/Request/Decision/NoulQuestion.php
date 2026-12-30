<?php
/**
 * @copyright   Copyright (C) 2010-2026 Combodo SARL
 * @author      Amine Ait-Ali (Combodo)
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

declare(strict_types=1);

namespace Itomig\iTop\Extension\AIBase\Request\Decision;

/**
 * Asks for the probability that a statement is true.
 */
final class NoulQuestion extends DecisionQuestion
{
	public function __construct(
		string $sInstructions,
		public readonly ?NoulCriteria $oCriteria = null,
	) {
		parent::__construct($sInstructions);
	}
}
