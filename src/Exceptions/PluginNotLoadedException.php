<?php

declare(strict_types=1);

namespace Pest\Browser\Exceptions;

use LogicException;
use NunoMaduro\Collision\Contracts\RenderlessEditor;
use NunoMaduro\Collision\Contracts\RenderlessTrace;

/**
 * @internal
 */
final class PluginNotLoadedException extends LogicException implements RenderlessEditor, RenderlessTrace
{
    /**
     * Creates a new exception instance.
     */
    public function __construct()
    {
        parent::__construct(
            'The Pest browser plugin was not loaded, because [vendor/pest-plugins.json] is missing or does not list it. This happens when Composer runs with its plugins disabled, for example as root. Please run [composer dump-autoload] with Composer plugins enabled to regenerate it.',
        );
    }
}
