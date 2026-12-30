<?php
/**
 * @copyright   Copyright (C) 2010-2026 Combodo SARL
 * @author      Amine Ait-Ali (Combodo)
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

declare(strict_types=1);

namespace Itomig\iTop\Extension\AIBase\Result\Decision;

final class DecisionResponse
{
	/**
	 * @param array<array-key, DecisionAnswer> $aAnswers Answers, keyed by question ID
	 * @param array<string, mixed> $aMetadata Optional provider and usage metadata.
	 */
	public function __construct(
		public readonly array $aAnswers,
		public readonly array $aMetadata = [],
	) {
	}
}
