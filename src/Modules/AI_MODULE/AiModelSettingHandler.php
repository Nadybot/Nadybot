<?php declare(strict_types=1);

namespace Nadybot\Modules\AI_MODULE;

use Amp\Http\Client\{HttpClientBuilder, Request};
use AO\Markup\{Build as B, Content, InlineContent};
use Nadybot\Core\{Attributes as NCA, Hydrator};
use Nadybot\Core\Exceptions\UserException;
use Nadybot\Core\SettingHandlers\SettingHandler;
use Nadybot\Modules\AI_MODULE\Attributes\AiModel;
use Psr\Log\LoggerInterface;

use Throwable;

/**
 * Class to represent an ai model setting
 */
#[NCA\SettingHandler(AiModel::TYPE)]
class AiModelSettingHandler extends SettingHandler {
	#[NCA\Inject]
	private HttpClientBuilder $builder;

	#[NCA\Inject]
	private AIController $aiController;

	#[NCA\Logger]
	private LoggerInterface $logger;

	/** {@inheritDoc} */
	public function getDescription(): Content {
		return B::aoxml(
			"For this setting you need to enter the name of a supported model.\n\n".
			"To change this setting:\n\n{syntax}",
			syntax: $this->saveSyntax('model'),
		);
	}

	/** Get a displayable representation of the setting */
	public function displayValue(string $sender): InlineContent {
		if (!isset($this->row->value) || $this->row->value === '') {
			return self::emptyValue('<none selected>');
		}
		return parent::displayValue($sender);
	}

	/** @throws UserException when the models cannot be listed */
	public function getOptions(): Content {
		$client = $this->builder->build();

		$request = new Request($this->aiController->aiApiUrl . '/models');
		if ($this->aiController->aiApiToken !== '') {
			$request->addHeader('Authorization', "Bearer {$this->aiController->aiApiToken}");
		}
		$response = $client->request($request);
		if ($response->getStatus() === 401) {
			throw new UserException('Your API token is invalid.');
		}
		if ($response->getStatus() !== 200) {
			$this->logger->error('Error fetching model list from API. Status: {status}, Body: {body}', [
				'status' => $response->getStatus(),
				'body' => $response->getBody()->buffer(),
			]);
			throw new UserException('Please choose a valid API endpoint first.');
		}
		$body = $response->getBody()->buffer();
		try {
			$modelList = Hydrator::hydrateString(Models\ModelList::class, $body);
		} catch (Throwable $e) {
			$this->logger->error('Error decoding model list from API. Body: {body}', [
				'body' => $body,
				'exception' => $e,
			]);
			throw new UserException('Error sending request to the API. Please check your logs.', previous: $e);
		}
		$labels = [];
		foreach ($modelList->data as $model) {
			$labels[$model->id] = $model->display_name ?? $model->id;
		}
		return B::section('Available Models')->add($this->choice($labels));
	}
}
