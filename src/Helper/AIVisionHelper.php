<?php
/*
 * @copyright Copyright (C) 2026 ITOMIG GmbH
 * @license http://opensource.org/licenses/AGPL-3.0
 *
 * This file is part of iTop.
 *
 * iTop is free software; you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * iTop is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with iTop. If not, see <http://www.gnu.org/licenses/>
 */

namespace Itomig\iTop\Extension\AIBase\Helper;

use Itomig\iTop\Extension\AIBase\Exception\AIInvalidImageException;

/**
 * Public image payload contract of ai-base (#64), usable by consumers of
 * ai-base before they call ContinueConversation().
 *
 * Consumers can check an image (type, size, base64) and get the detected media
 * type without duplicating the rules the engines apply, so a single bad image
 * can be skipped instead of making the whole image turn fail.
 *
 * All methods are pure functions: no database, no meta-model, no logging.
 */
class AIVisionHelper
{
	/**
	 * Maximum decoded size of one image (5 MiB).
	 */
	public const MAX_VISION_IMAGE_BYTES = 5 * 1024 * 1024;

	/**
	 * Media types accepted for image input.
	 */
	public const SUPPORTED_MEDIA_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

	/**
	 * Detects the media type of an image from its first bytes.
	 *
	 * @param string $sBinary The raw (decoded) image bytes
	 * @return string|null The media type, or null when the bytes are not a supported image
	 */
	public static function detectMediaType(string $sBinary): ?string
	{
		if (str_starts_with($sBinary, "\x89PNG\x0D\x0A\x1A\x0A")) {
			return 'image/png';
		}
		if (str_starts_with($sBinary, "\xFF\xD8")) {
			return 'image/jpeg';
		}
		$sGifHeader = substr($sBinary, 0, 6);
		if ($sGifHeader === 'GIF87a' || $sGifHeader === 'GIF89a') {
			return 'image/gif';
		}
		if (strlen($sBinary) >= 12 && str_starts_with($sBinary, 'RIFF') && substr($sBinary, 8, 4) === 'WEBP') {
			return 'image/webp';
		}

		return null;
	}

	/**
	 * Validates one image payload and returns its normalized form.
	 *
	 * @param mixed $mImage A payload array {data: base64 string, media_type: string}
	 * @return array{data: string, media_type: string}
	 * @throws AIInvalidImageException When the image violates the payload contract
	 */
	public static function validateImage(mixed $mImage): array
	{
		if (!is_array($mImage)) {
			throw new AIInvalidImageException('Invalid image: expected an image object.');
		}

		$sData = preg_replace('/\s+/', '', trim((string) ($mImage['data'] ?? '')));
		$sMediaType = strtolower(trim((string) ($mImage['media_type'] ?? '')));

		if ($sData === '' || $sMediaType === '') {
			throw new AIInvalidImageException('Invalid image: data and media_type are required.');
		}

		if (!in_array($sMediaType, self::SUPPORTED_MEDIA_TYPES, true)) {
			throw new AIInvalidImageException("Invalid image: unsupported media type '{$sMediaType}'.");
		}

		if (preg_match('/^[a-zA-Z0-9+\/]*={0,2}$/', $sData) !== 1) {
			throw new AIInvalidImageException('Invalid image: data is not valid base64.');
		}

		$iMaxBase64Length = 4 * intdiv(self::MAX_VISION_IMAGE_BYTES + 2, 3);
		if (strlen($sData) > $iMaxBase64Length) {
			throw new AIInvalidImageException('Invalid image: encoded data exceeds the maximum image size.');
		}

		$sBinaryData = base64_decode($sData, true);
		if ($sBinaryData === false) {
			throw new AIInvalidImageException('Invalid image: data is not valid base64.');
		}

		if (strlen($sBinaryData) > self::MAX_VISION_IMAGE_BYTES) {
			throw new AIInvalidImageException('Invalid image: decoded data exceeds the maximum image size.');
		}

		$sDetectedMediaType = self::detectMediaType($sBinaryData);
		if ($sDetectedMediaType === null || $sDetectedMediaType !== $sMediaType) {
			throw new AIInvalidImageException('Invalid image: media_type does not match the image data.');
		}

		return [
			'data' => $sData,
			'media_type' => $sMediaType,
		];
	}

	/**
	 * Validates and normalizes a list of image payloads.
	 *
	 * @param array<int, mixed> $aImages
	 * @return array<int, array{data: string, media_type: string}>
	 * @throws AIInvalidImageException On the first invalid entry
	 */
	public static function normalizeImages(array $aImages): array
	{
		if ($aImages === []) {
			throw new AIInvalidImageException('At least one valid image is required for image input.');
		}

		$aNormalizedImages = [];
		foreach ($aImages as $iIndex => $mImage) {
			try {
				$aNormalizedImages[] = self::validateImage($mImage);
			} catch (AIInvalidImageException $e) {
				// validateImage() messages start with "Invalid image: " — strip
				// it so the indexed message keeps the original wording
				// "Invalid image at index N: <reason>".
				$sReason = preg_replace('/^Invalid image: /', '', $e->getMessage());
				throw new AIInvalidImageException("Invalid image at index {$iIndex}: {$sReason}", 0, $e);
			}
		}

		return $aNormalizedImages;
	}
}
