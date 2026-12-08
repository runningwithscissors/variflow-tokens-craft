<?php

namespace BisonDigital\Variflow\Craft\events;

use BisonDigital\Variflow\Platform\Build\BuildRecord;
use yii\base\Event;

/** Builds::EVENT_AFTER_PUBLISH: the build that just went live (EE: the variflow_build_published hook). */
class BuildEvent extends Event
{
    public ?BuildRecord $build = null;
}
