<?php

namespace BisonDigital\Variflow\Craft\console\controllers;

use BisonDigital\Variflow\Core\Version;
use BisonDigital\Variflow\Craft\doctor\Doctor;
use BisonDigital\Variflow\Craft\doctor\DoctorProbe;
use Craft;

/**
 * Checks Variflow's set-up on this site and says what to fix: exit 0 when nothing failed
 * (warnings are fine), 1 otherwise.
 *
 *   php craft variflow/doctor [--site=<handle|id>] [--no-http] [--json]
 */
class DoctorController extends SiteController
{
    /** @var bool Skip requesting the live CSS file over HTTP. */
    public $noHttp = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['site', 'noHttp', 'json']);
    }

    /** Check the set-up. */
    public function actionIndex(): int
    {
        $site = $this->selectedSites(false)[0];
        $checks = (new Doctor())->check((new DoctorProbe())->facts($site, ! $this->noHttp));

        if ($this->json) {
            $this->stdout(json_encode(['version' => Version::VERSION, 'site' => $site->shortName, 'checks' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

            return Doctor::exitCode($checks);
        }

        $this->write(sprintf('Variflow Tokens %s · site %s · PHP %s · Craft %s', Version::VERSION, $site->shortName, PHP_VERSION, Craft::$app->getVersion()));
        $this->write();
        $marks = [Doctor::OK => '  ok  ', Doctor::WARN => '  warn', Doctor::FAIL => '  FAIL'];
        foreach ($checks as $c) {
            $line = sprintf('%s  %-22s %s', $marks[$c['status']], $c['label'], $c['detail']);
            $c['status'] === Doctor::FAIL ? $this->error($line) : $this->write($line);
            if ($c['advice'] !== '') {
                $this->write('        → ' . $c['advice']);
            }
        }
        $this->write();
        $this->write(Doctor::summary($checks));

        return Doctor::exitCode($checks);
    }
}
