<?php
/**
 * @copyright   Copyright (C) 2010-2026 Combodo SARL
 * @author      Amine Ait-Ali (Combodo)
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

declare(strict_types=1);

namespace Itomig\iTop\Extension\AIBase\Request;

final class DecisionRequest
{
	/**
	 * @param string|array<array-key, mixed> $mState
	 * @param array<array-key, mixed> $aQuestions DecisionQuestion instances, keyed by question ID
	 */
	public function __construct(
		public readonly string|array $mState,
		public readonly array $aQuestions,
	) {
	}
}
