<?php

namespace BisonDigital\Variflow\Platform\Integration;

/**
 * What the `variflow_content_sources` extension hook hands your extension. Public API (1.2.0),
 * stable until 2.0.
 *
 *     public function variflow_content_sources($registrar)
 *     {
 *         $registrar->add(new NotesSource());
 *     }
 *
 * The hook fires once per request, the first time Variflow needs its sources. A source whose
 * name is invalid or already taken, or that throws, is skipped and logged, and variflow:doctor
 * lists it; nothing else is affected.
 */
final class Registrar
{
    /** @internal Variflow creates this; add-ons receive it from the hook. */
    public function __construct(private readonly \Closure $add)
    {
    }

    /** Register a source. False when it was skipped (see variflow:doctor for why). */
    public function add(ContentSource $source): bool
    {
        return (bool) ($this->add)($source);
    }
}
