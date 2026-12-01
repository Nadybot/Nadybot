<?php declare(strict_types=1);

namespace Nadybot\Core\SettingHandlers;

use AO\Markup\{Build as B, Content, InlineContent};
use Nadybot\Core\{Attributes as NCA, ModuleInstance, Registry, Safe, Text};
use Nadybot\Core\Exceptions\UserException;
use Nadybot\Core\Types\TemplateFormat;

use ReflectionAttribute;

use ReflectionObject;

/**
 * Class to represent a setting with a template value for Nadybot
 */
#[NCA\SettingHandler('template')]
class TemplateSettingHandler extends SettingHandler {
	#[NCA\Inject]
	private Text $text;

	/** {@inheritDoc} */
	public function displayValue(string $sender): InlineContent {
		return $this->render($this->row->value ?? '');
	}

	/** {@inheritDoc} */
	public function getOptions(): ?Content {
		if (!strlen($this->row->options??'')) {
			return null;
		}
		$labels = [];
		if (strlen($this->row->intoptions??'')) {
			foreach ($this->optionsByValue() as $template => $label) {
				$labels[$template] = B::format('{label}: {example}', label: $label, example: $this->render($template));
			}
		} else {
			foreach (explode(';', $this->row->options??'') as $template) {
				$labels[$template] = $this->render($template);
			}
		}
		return B::section('Predefined Values')->add($this->choice($labels));
	}

	/** Describe the valid values for this setting */
	public function getDescription(): Content {
		return B::aoxml(
			"For this setting you can enter any text you want (max. 255 characters).\n".
			"The text will have tokens set inside curly brackets parsed (see below)\n".
			"To change this setting:\n\n{syntax}",
			syntax: $this->saveSyntax('text'),
		);
	}

	/**
	 * Change this setting
	 *
	 * @throws UserException if the string is longer than 255 characters
	 */
	public function save(string $newValue): string {
		if (strlen($newValue) > 255) {
			throw new UserException('Your text can not be longer than 255 characters.');
		}
		if ($this->format() !== TemplateFormat::Bbml) {
			return html_entity_decode($newValue, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
		}
		$colors = $this->text->getColors();
		$colorNames = implode(
			'|',
			array_map(
				static fn (string $tag): string => preg_quote(substr($tag, 1, -1), '/'),
				[...array_keys($colors), '<myname>', '<end>', '<i>', '<u>', '</i>', '</u>']
			)
		);
		$newValue = Safe::pregReplace("/&lt;({$colorNames})&gt;/", '<$1>', $newValue);
		return $newValue;
	}

	/** A template with the example values of its placeholders */
	private function render(string $template): InlineContent {
		$format = $this->format();
		$examples = $this->getAttribute()->exampleValues ?? [];
		if ($format === TemplateFormat::AoXml) {
			// Attributes cannot hold content, so string examples of AoXml templates are AoXml
			$examples = array_map(
				fn (null|string|int|float|InlineContent $value): null|string|int|float|InlineContent => is_string($value)
					? ($this->markup->inlineAoXml($value) ?? $value)
					: $value,
				$examples
			);
		}
		return $this->markup->renderTemplate($template, $format, $examples);
	}

	/** The markup this setting's templates are written in */
	private function format(): TemplateFormat {
		return $this->getAttribute()->format ?? TemplateFormat::Bbml;
	}

	private function getAttribute(): ?NCA\Setting\Template {
		$instances = Registry::getAllInstances();
		foreach ($instances as $instance) {
			if (!($instance instanceof ModuleInstance)) {
				continue;
			}
			if ($instance->getModuleName() !== $this->row->module) {
				continue;
			}
			$refObj = new ReflectionObject($instance);
			foreach ($refObj->getProperties() as $refProp) {
				foreach ($refProp->getAttributes(NCA\Setting\Template::class, ReflectionAttribute::IS_INSTANCEOF) as $refAttr) {
					$attr = $refAttr->newInstance();
					$attr->name ??= Text::toSnakeCase($refProp->getName());
					if ($attr->name === $this->row->name) {
						return $attr;
					}
				}
			}
		}
		return null;
	}
}
