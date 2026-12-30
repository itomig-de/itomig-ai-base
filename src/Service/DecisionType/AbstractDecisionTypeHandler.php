<?php
/**
 * @copyright   Copyright (C) 2010-2026 Combodo SARL
 * @author      Amine Ait-Ali (Combodo)
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

declare(strict_types=1);

namespace Itomig\iTop\Extension\AIBase\Service\DecisionType;

use Itomig\iTop\Extension\AIBase\Exception\AIResponseException;

/**
 * Constraints on provider answers, as documented for System One models.
 */
abstract class AbstractDecisionTypeHandler implements iAIDecisionTypeHandlerInterface
{
	/**
	 * @throws AIResponseException if the value is not a finite number within the bounds
	 */
	protected function ValidateRange(mixed $mValue, float $fMin, float $fMax, string $sName): void
	{
		if ((!is_int($mValue) && !is_float($mValue)) || !is_finite($mValue)
			|| $mValue < $fMin || $mValue > $fMax) {
			throw new AIResponseException("The decision provider returned an invalid $sName.");
		}
	}

	/**
	 * @param array<array-key, mixed> $aProbabilities
	 * @param array<array-key, mixed> $aCriteria Criteria whose keys the probabilities must match
	 *
	 * @throws AIResponseException
	 */
	protected function ValidateProbabilities(array $aProbabilities, array $aCriteria): void
	{
		if (count($aProbabilities) !== count($aCriteria) || array_diff_key($aCriteria, $aProbabilities) !== []) {
			throw new AIResponseException('The decision provider returned probabilities that do not match the criteria.');
		}

		foreach ($aProbabilities as $mProbability) {
			$this->ValidateRange($mProbability, 0.0, 1.0, 'probability');
		}
	}
}
