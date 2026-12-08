<?php

namespace BisonDigital\Variflow\Platform\Import;

/** CSS that can't be imported: outside the site root, not .css, too big, empty or unreadable. */
final class ImportRefused extends \RuntimeException
{
}
