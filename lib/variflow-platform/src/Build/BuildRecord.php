<?php

namespace BisonDigital\Variflow\Platform\Build;

/** One row of variflow_builds. File names are relative to the site's output folder. */
final class BuildRecord
{
    public const LIVE = 'live';
    public const SUPERSEDED = 'superseded';
    public const FAILED = 'failed';

    public function __construct(
        public readonly ?int $id,
        public readonly int $siteId,
        public readonly string $fileHash,
        public readonly string $status,
        public readonly ?string $cssFile,
        public readonly ?string $manifestFile,
        public readonly ?string $reportJson,
        public readonly ?string $diffJson,
        public readonly string $triggeredBy,
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }

    /** The compiled hash, from "tokens.<hash>.css". */
    public function cssHash(): ?string
    {
        return $this->cssFile !== null && preg_match('/^tokens\.([0-9a-f]+)\.css$/', $this->cssFile, $m) === 1 ? $m[1] : null;
    }

    /** The token files' hash as people see it: its first 7 characters. */
    public function shortFileHash(): string
    {
        return substr($this->fileHash, 0, 7);
    }

    /**
     * How a build is named to people, the same in the CLI and the control panel:
     * "Build #774 · file 02d5d59 · CSS tokens.2f76b50.css". The CSS part is left out when the
     * build has no CSS (it failed, or retention removed its files).
     */
    public function label(): string
    {
        return sprintf('Build #%d · %s', (int) $this->id, $this->hashes());
    }

    /** The label after "Build #774": "file 02d5d59 · CSS tokens.2f76b50.css". */
    public function hashes(): string
    {
        return 'file ' . $this->shortFileHash() . ($this->cssFile === null ? '' : ' · CSS ' . $this->cssFile);
    }

    public function sourceFile(): ?string
    {
        $hash = $this->cssHash();

        return $hash === null ? null : 'tokens.' . $hash . '.source.json';
    }

    /**
     * The layout stylesheet's name (1.3.0). Only builds of a token file with a grid write it; the
     * name is listed for every build, so retention removes it whenever it's there.
     */
    public function layoutFile(): ?string
    {
        $hash = $this->cssHash();

        return $hash === null ? null : \BisonDigital\Variflow\Core\Compile\CompileResult::layoutFile($hash);
    }

    /**
     * The motion stylesheet's name (1.5.0). Only builds of a token file with motion presets write
     * it; like the layout stylesheet it's listed for every build, so retention removes it.
     */
    public function motionFile(): ?string
    {
        $hash = $this->cssHash();

        return $hash === null ? null : \BisonDigital\Variflow\Core\Compile\CompileResult::motionFile($hash);
    }

    /** The motion script's name (1.5.0), beside the motion stylesheet. */
    public function motionScriptFile(): ?string
    {
        $hash = $this->cssHash();

        return $hash === null ? null : \BisonDigital\Variflow\Core\Compile\CompileResult::motionScriptFile($hash);
    }

    /** @return list<string> */
    public function files(): array
    {
        return array_values(array_filter([$this->cssFile, $this->manifestFile, $this->sourceFile(), $this->layoutFile(), $this->motionFile(), $this->motionScriptFile()]));
    }

    public function hasFiles(): bool
    {
        return $this->cssFile !== null;
    }

    public function with(array $changes): self
    {
        $values = get_object_vars($this);
        foreach ($changes as $key => $value) {
            $values[$key] = $value;
        }

        return new self(...$values);
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'siteId' => $this->siteId,
            'status' => $this->status,
            'hash' => $this->cssHash(),
            'fileHash' => $this->fileHash,
            'label' => $this->label(),
            'cssFile' => $this->cssFile,
            'manifestFile' => $this->manifestFile,
            'triggeredBy' => $this->triggeredBy,
            'createdAt' => $this->createdAt->format('Y-m-d H:i:s'),
            'filesKept' => $this->hasFiles(),
        ];
    }
}
