<?php
/**
 * @copyright   Copyright (C) 2010-2026 Combodo SARL
 * @author      Amine Ait-Ali (Combodo)
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

declare(strict_types=1);

namespace Itomig\iTop\Extension\AIBase\Request\Decision;

/**
 * Descriptions of what makes a Noul statement true, respectively false.
 */
final class NoulCriteria
{
	public function __construct(
		public readonly string $sTrue,
		public readonly string $sFalse,
	) {
	}
}
