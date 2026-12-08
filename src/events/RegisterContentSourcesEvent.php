<?php

namespace BisonDigital\Variflow\Craft\events;

use BisonDigital\Variflow\Platform\Integration\Registrar;
use yii\base\Event;

/**
 * Usage::EVENT_REGISTER_CONTENT_SOURCES (EE: the variflow_content_sources hook): register a
 * ContentSource so usage tracking, the build guard and renames cover your plugin's own storage.
 *
 *     Event::on(Usage::class, Usage::EVENT_REGISTER_CONTENT_SOURCES, function (RegisterContentSourcesEvent $e) {
 *         $e->registrar->add(new NotesSource());
 *     });
 *
 * Fired once per request, the first time Variflow needs its sources.
 */
class RegisterContentSourcesEvent extends Event
{
    public Registrar $registrar;
}
