<?php

namespace BisonDigital\Variflow\Platform\Sources;

/**
 * The CMS's own field storage, as a content source: the one source whose locations are native
 * (Location::isNative()). Its rows are kept current by the field as it saves, and its writes are
 * covered by the CMS's own entry revisions, so rewrites don't log them for Undo. Each CMS has
 * exactly one (EE: ChannelSource, `channel`). Internal.
 */
interface NativeSource extends BuiltInSource
{
}
