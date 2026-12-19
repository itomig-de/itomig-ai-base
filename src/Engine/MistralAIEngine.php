<?php
/*
 * @copyright Copyright (C) 2024,2025 ITOMIG GmbH
 * @license http://opensource.org/licenses/AGPL-3.0
 * @author Lars Kaltefleiter <lars.kaltefleiter@itomig.de>
 * @author David Gümbel <david.guembel@itomig.de>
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

namespace Itomig\iTop\Extension\AIBase\Engine;

use GuzzleHttp\Exception\ConnectException;
use Itomig\iTop\Extension\AIBase\Contracts\iAIVisionEngine;
use Itomig\iTop\Extension\AIBase\Exception\AIInvalidImageException;
use Itomig\iTop\Extension\AIBase\Exception\AINetworkException;
use LLPhant\Chat\ChatInterface;
use LLPhant\Chat\Message;
use LLPhant\Chat\Vision\ImageQuality;
use LLPhant\Chat\Vision\ImageSource;
use LLPhant\Chat\Vision\VisionMessage;
use LLPhant\MistralAIConfig;
use LLPhant\Chat\MistralAIChat;

class MistralAIEngine extends GenericAIEngine implements iAIEngineInterface, iAIVisionEngine
{

	/**
	 * @inheritDoc
	 */
	public static function GetEngineName(): string
	{
		return 'MistralAI';
	}

	/**
	 * @inheritDoc
	 */
	public static function GetEngine(array $configuration): MistralAIEngine
	{
		$url = $configuration['url'] ?? 'https://api.mistral.ai/v1/chat/completions';
		$model = $configuration['model'] ?? 'mistral-large-latest';
		$apiKey = $configuration['api_key'] ?? '';
		$supportsVision = self::GetConfiguredVisionSupport($configuration);
		$aModelOptions = self::ReadModelOptions($configuration);

		return new self($url, $apiKey, $model, $supportsVision, $aModelOptions);
	}

	/**
	 * Ask Mistral AI a question, retrieve the answer and return it in text form
	 *
	 * @param string $message
	 * @param string $systemInstruction optional - the System prompt (if a specific one is required)
	 * @return string the textual response
	 */
	public function GetCompletion(string $message, string $systemInstruction = '') : string
	{
		$oChat = $this->createChatInstance();
		$oChat->setSystemMessage($systemInstruction);
		try {
			$response = $oChat->generateText($message);
		} catch (\LLPhant\Exception\HttpException $e) {
			throw $this->classifyHttpException($e);
		} catch (ConnectException $e) {
			throw new AINetworkException('AI engine unreachable: ' . $e->getMessage(), 0, $e);
		} catch (\Throwable $e) {
			throw new AINetworkException('Unexpected AI engine error: ' . $e->getMessage(), 0, $e);
		}
		\IssueLog::Debug(__METHOD__);
		\IssueLog::Debug($response);
		return $response;
	}

	/**
	 * Creates and returns an instance of MistralAIChat.
	 *
	 * @return ChatInterface
	 */
	protected function createChatInstance(): ChatInterface
	{
		$oConfig = new MistralAIConfig();
		$oConfig->apiKey = $this->apiKey;
		$oConfig->url = $this->url;
		$oConfig->model = $this->model;
		// Passed through verbatim into the chat completion request body
		// (temperature, max_tokens, ...), #86/#41.
		$oConfig->modelOptions = $this->aModelOptions;
		$oChat = new MistralAIChat($oConfig);
		return $oChat;
	}

	public function CreateVisionMessage(string $sContent, array $aImages): Message
	{
		$aImages = $this->NormalizeVisionImages($aImages);
		$aImageSources = [];

		foreach ($aImages as $aImage) {
			try {
				$aImageSources[] = new ImageSource(
					$aImage['data'],
					ImageQuality::Auto
				);
			} catch (\InvalidArgumentException $e) {
				throw new AIInvalidImageException(
					'Unable to construct the Mistral image payload.',
					0,
					$e
				);
			}
		}

		return VisionMessage::fromImages(
			$aImageSources,
			$sContent
		);
	}
}
