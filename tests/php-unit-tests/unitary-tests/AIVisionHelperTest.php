<?php
/**
 * Unit tests for the public image payload contract (AIVisionHelper), used by
 * consumers of ai-base to validate images before calling ContinueConversation().
 *
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Itomig\iTop\AiBase\Test;

use Combodo\iTop\Test\UnitTest\ItopTestCase;
use Itomig\iTop\Extension\AIBase\Exception\AIInvalidImageException;
use Itomig\iTop\Extension\AIBase\Helper\AIVisionHelper;

class AIVisionHelperTest extends ItopTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		$this->RequireOnceItopFile('/env-production/itomig-ai-base/vendor/autoload.php');
	}

	private function validImage(string $sFormat): string
	{
		$sBytes = match ($sFormat) {
			'png' => "\x89PNG\x0D\x0A\x1A\x0A" . str_repeat(chr(0), 12),
			'jpeg' => "\xFF\xD8\xFF\xE0" . str_repeat(chr(0), 12),
			'gif' => 'GIF89a' . str_repeat(chr(0), 12),
			'webp' => 'RIFF' . str_repeat(chr(0), 4) . 'WEBP' . str_repeat(chr(0), 8),
			default => throw new \InvalidArgumentException('Unsupported test image format.'),
		};

		return base64_encode($sBytes);
	}

	public function testDetectMediaTypeFromMagicBytes(): void
	{
		static::assertSame('image/png', AIVisionHelper::detectMediaType("\x89PNG\x0D\x0A\x1A\x0A" . 'x'));
		static::assertSame('image/jpeg', AIVisionHelper::detectMediaType("\xFF\xD8\xFF\xE0" . 'x'));
		static::assertSame('image/gif', AIVisionHelper::detectMediaType('GIF87a' . 'x'));
		static::assertSame('image/gif', AIVisionHelper::detectMediaType('GIF89a' . 'x'));
		static::assertSame('image/webp', AIVisionHelper::detectMediaType('RIFF1234WEBP' . 'x'));
		static::assertNull(AIVisionHelper::detectMediaType('%PDF-1.7'));
		static::assertNull(AIVisionHelper::detectMediaType(''));
	}

	public function testValidateImageReturnsNormalizedPayload(): void
	{
		$aResult = AIVisionHelper::validateImage([
			'data' => " \n" . $this->validImage('png') . ' ',
			'media_type' => ' IMAGE/PNG ',
		]);

		static::assertSame($this->validImage('png'), $aResult['data']);
		static::assertSame('image/png', $aResult['media_type']);
	}

	/**
	 * @dataProvider provideValidFormats
	 */
	public function testValidateImageAcceptsAllSupportedFormats(string $sFormat, string $sMediaType): void
	{
		$aResult = AIVisionHelper::validateImage([
			'data' => $this->validImage($sFormat),
			'media_type' => $sMediaType,
		]);

		static::assertSame($sMediaType, $aResult['media_type']);
	}

	public static function provideValidFormats(): array
	{
		return [
			'png' => ['png', 'image/png'],
			'jpeg' => ['jpeg', 'image/jpeg'],
			'gif' => ['gif', 'image/gif'],
			'webp' => ['webp', 'image/webp'],
		];
	}

	public function testValidateImageRejectsNonArray(): void
	{
		$this->expectException(AIInvalidImageException::class);
		AIVisionHelper::validateImage('not-an-image');
	}

	public function testValidateImageRejectsMissingFields(): void
	{
		$this->expectException(AIInvalidImageException::class);
		$this->expectExceptionMessage('data and media_type are required');
		AIVisionHelper::validateImage(['data' => $this->validImage('png')]);
	}

	public function testValidateImageRejectsUnsupportedMediaType(): void
	{
		$this->expectException(AIInvalidImageException::class);
		$this->expectExceptionMessage('unsupported media type');
		AIVisionHelper::validateImage(['data' => $this->validImage('png'), 'media_type' => 'image/bmp']);
	}

	public function testValidateImageRejectsInvalidBase64(): void
	{
		$this->expectException(AIInvalidImageException::class);
		$this->expectExceptionMessage('not valid base64');
		AIVisionHelper::validateImage(['data' => 'https://example.com/image.png', 'media_type' => 'image/png']);
	}

	public function testValidateImageRejectsOversizedImage(): void
	{
		$this->expectException(AIInvalidImageException::class);
		$this->expectExceptionMessage('exceeds the maximum image size');
		AIVisionHelper::validateImage([
			'data' => base64_encode("\x89PNG\x0D\x0A\x1A\x0A" . str_repeat(chr(0), AIVisionHelper::MAX_VISION_IMAGE_BYTES)),
			'media_type' => 'image/png',
		]);
	}

	public function testValidateImageRejectsMediaTypeMismatch(): void
	{
		$this->expectException(AIInvalidImageException::class);
		$this->expectExceptionMessage('media_type does not match the image data');
		AIVisionHelper::validateImage([
			'data' => base64_encode('this is not an image'),
			'media_type' => 'image/png',
		]);
	}

	public function testNormalizeImagesRejectsEmptyList(): void
	{
		$this->expectException(AIInvalidImageException::class);
		$this->expectExceptionMessage('At least one valid image is required');
		AIVisionHelper::normalizeImages([]);
	}

	public function testNormalizeImagesReportsTheFailingIndex(): void
	{
		$this->expectException(AIInvalidImageException::class);
		$this->expectExceptionMessage('Invalid image at index 1:');
		AIVisionHelper::normalizeImages([
			['data' => $this->validImage('png'), 'media_type' => 'image/png'],
			['data' => '', 'media_type' => 'image/png'],
		]);
	}

	public function testNormalizeImagesKeepsTheOriginalMessageWording(): void
	{
		$this->expectException(AIInvalidImageException::class);
		$this->expectExceptionMessage('Invalid image at index 0: expected an image object.');
		AIVisionHelper::normalizeImages(['not-an-image']);
	}

	public function testNormalizeImagesKeepsOrder(): void
	{
		$aResult = AIVisionHelper::normalizeImages([
			['data' => $this->validImage('gif'), 'media_type' => 'image/gif'],
			['data' => $this->validImage('jpeg'), 'media_type' => 'image/jpeg'],
		]);

		static::assertSame(['image/gif', 'image/jpeg'], array_column($aResult, 'media_type'));
	}
}
