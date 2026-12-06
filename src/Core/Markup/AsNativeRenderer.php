<?php declare(strict_types=1);

namespace Nadybot\Core\Markup;

use Attribute;

/**
 * Declares the export format that a native widget renderer renders for
 *
 * Renderers are provided like widgets: a class implementing
 * `AO\Markup\Export\NativeRenderer` with this attribute is registered at boot,
 * no registration needed. The attribute carries the export format, the widget
 * class comes from the renderer's getWidgetClass().
 *
 * A renderer's instance is created once and shared across all messages, so
 * render() must keep no per-message state. Its constructor needs no required
 * parameters.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class AsNativeRenderer {
	public function __construct(
		/** The export format the renderer applies to */
		public readonly NativeRendererFormat $format,
	) {
	}
}
