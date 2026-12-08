<?php

namespace BisonDigital\Variflow\Craft;

use BisonDigital\Variflow\Craft\fields\TokenField;
use BisonDigital\Variflow\Craft\models\Settings;
use BisonDigital\Variflow\Craft\events\BuildEvent;
use BisonDigital\Variflow\Craft\jobs\SettleChanges;
use BisonDigital\Variflow\Craft\services\Assets;
use BisonDigital\Variflow\Craft\services\Builds;
use BisonDigital\Variflow\Craft\services\Changes;
use BisonDigital\Variflow\Craft\services\Conversions;
use BisonDigital\Variflow\Craft\services\Integration;
use BisonDigital\Variflow\Craft\services\SiteConfigs;
use BisonDigital\Variflow\Craft\services\Usage;
use BisonDigital\Variflow\Craft\twig\CpExtension;
use BisonDigital\Variflow\Craft\twig\Extension;
use BisonDigital\Variflow\Craft\variables\VariflowVariable;
use BisonDigital\Variflow\Craft\web\assets\PickerAsset;
use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\base\ElementInterface;
use craft\errors\InvalidElementException;
use craft\events\DraftEvent;
use craft\events\ElementEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\services\Drafts;
use craft\services\Elements;
use craft\services\Fields;
use craft\services\UserPermissions;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\View;
use yii\base\Event;

/**
 * Variflow Tokens for Craft CMS: W3C DTCG design tokens compiled to hashed CSS, with rollback
 * and Twig functions to load it.
 *
 * @property-read Builds      $builds
 * @property-read SiteConfigs $siteConfigs
 * @property-read Usage       $usage
 * @property-read Changes     $changes
 * @property-read Conversions $conversions
 * @property-read Assets      $assets      Tokens › Assets (C6)
 * @property-read Integration $integration the Integration API for other plugins (C6; API_VERSION 6 since 1.5.0)
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    /** Tokens, a token's detail and Schemes (with accessPlugin-variflow). */
    public const PERMISSION_VIEW = 'variflow-viewTokens';

    /** Run a build and roll back from the CP (EE: super admins). */
    public const PERMISSION_BUILDS = 'variflow-manageBuilds';

    /** Save the per-site settings. */
    public const PERMISSION_SETTINGS = 'variflow-manageSettings';

    public string $schemaVersion = '0.4.0';

    public bool $hasCpSection = true;

    public bool $hasCpSettings = false;

    public static function config(): array
    {
        return [
            'components' => [
                'builds' => Builds::class,
                'siteConfigs' => SiteConfigs::class,
                'usage' => Usage::class,
                'changes' => Changes::class,
                'conversions' => Conversions::class,
                'assets' => Assets::class,
                'integration' => Integration::class,
            ],
        ];
    }

    /** The Fernhaven demo token file, for variflow/init --demo. */
    public static function demoPath(): string
    {
        return dirname(__DIR__) . '/resources/demo/fernhaven.tokens.json';
    }

    public function init(): void
    {
        parent::init();

        Craft::$app->getView()->registerTwigExtension(new Extension());
        Event::on(Fields::class, Fields::EVENT_REGISTER_FIELD_TYPES, static function (RegisterComponentTypesEvent $event): void {
            $event->types[] = TokenField::class;
        });
        $this->trackUsage();
        // After a build publishes (EE's PublishHook): settle the site's renames and deprecations.
        // Console builds settle at once; CP builds queue it, so the request stays quick.
        Event::on(Builds::class, Builds::EVENT_AFTER_PUBLISH, function (BuildEvent $event): void {
            // The Integration API reads each site's live build once a request; this one changed.
            $this->integration->reset();
            try {
                if (Craft::$app->getRequest()->getIsConsoleRequest()) {
                    $this->changes->settle($this->siteConfigs->forSite($event->build->siteId), false, $event->build->id);
                } else {
                    \craft\helpers\Queue::push(new SettleChanges(['siteId' => $event->build->siteId, 'buildId' => $event->build->id]));
                }
            } catch (\Throwable $e) {
                Craft::error('Variflow: settling changes after build #' . $event->build->id . ' failed: ' . $e->getMessage(), 'variflow');
            }
        });
        Event::on(Drafts::class, Drafts::EVENT_BEFORE_APPLY_DRAFT, static function (DraftEvent $event): void {
            self::guardDraft($event->draft);
        });
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, static function (RegisterUserPermissionsEvent $event): void {
            $event->permissions[] = [
                'heading' => 'Variflow Tokens',
                'permissions' => [
                    self::PERMISSION_VIEW => ['label' => 'View tokens, schemes and builds'],
                    self::PERMISSION_BUILDS => ['label' => 'Run builds and roll back'],
                    self::PERMISSION_SETTINGS => ['label' => 'Change settings'],
                ],
            ];
        });
        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, static function (Event $event): void {
            $event->sender->set('variflow', VariflowVariable::class);
        });

        Craft::$app->onInit(function (): void {
            $request = Craft::$app->getRequest();
            if ($request->getIsConsoleRequest() || ! $request->getIsCpRequest()) {
                return;
            }
            Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, static function (RegisterUrlRulesEvent $event): void {
                $event->rules['variflow'] = 'variflow/cp/tokens';
                $event->rules['variflow/tokens'] = 'variflow/cp/tokens';
                $event->rules['variflow/token'] = 'variflow/cp/token';
                $event->rules['variflow/schemes'] = 'variflow/cp/schemes';
                $event->rules['variflow/assets'] = 'variflow/assets/index';
                $event->rules['variflow/builds'] = 'variflow/cp/builds';
                $event->rules['variflow/builds/<id:\\d+>'] = 'variflow/cp/build';
                $event->rules['variflow/settings'] = 'variflow/cp/settings';
                $event->rules['variflow/change'] = 'variflow/changes/change';
                $event->rules['variflow/remap'] = 'variflow/changes/remap';
                $event->rules['variflow/import'] = 'variflow/import/index';
                $event->rules['variflow/convert'] = 'variflow/convert/index';
                $event->rules['variflow/convert/<id:\\d+>'] = 'variflow/convert/result';
                $event->rules['variflow/health'] = 'variflow/cp/health';
                $event->rules['variflow/health/check'] = 'variflow/cp/health-check';
                $event->rules['variflow/docs'] = 'variflow/docs/index';
                $event->rules['variflow/docs/<page:[a-z0-9-]+>'] = 'variflow/docs/index';
            });
            Craft::$app->getView()->registerTwigExtension(new CpExtension());
            // API 6: the picker loader on every CP page, so a <vf-picker> that arrives after the
            // page loads (a fragment, a slideout, another plugin's innerHTML) still gets its script.
            Event::on(View::class, View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE, static function (): void {
                try {
                    PickerAsset::registerLoader(Craft::$app->getView());
                } catch (\Throwable $e) {
                    Craft::warning('Variflow: the picker loader failed: ' . $e->getMessage(), 'variflow');
                }
            });
            // When the request starts, not now: other plugins (Builder) register their content
            // sources in their own onInit callbacks, which run after this one. Building here would
            // fix this request's source list without them, so the build guard wouldn't see their
            // content and Health would call their usage rows unknown.
            Craft::$app->on(\yii\base\Application::EVENT_BEFORE_REQUEST, function (): void {
                $this->autoBuild();
            });
        });
    }

    public function getCpNavItem(): ?array
    {
        $item = parent::getCpNavItem();
        $item['label'] = 'Variflow Tokens';
        $item['subnav'] = [
            'tokens' => ['label' => 'Tokens', 'url' => 'variflow'],
            'schemes' => ['label' => 'Schemes', 'url' => 'variflow/schemes'],
            'assets' => ['label' => 'Assets', 'url' => 'variflow/assets'],
            'builds' => ['label' => 'Builds', 'url' => 'variflow/builds'],
            'settings' => ['label' => 'Settings', 'url' => 'variflow/settings'],
            'health' => ['label' => 'Health', 'url' => 'variflow/health'],
            'docs' => ['label' => 'Docs', 'url' => 'variflow/docs'],
        ];

        return $item;
    }

    /**
     * Keep the usage index current, as EE's field and hooks do: each site's save of a canonical
     * element (propagation fires one per site), deletes (with nested entries) and restores.
     * A failure is logged and never blocks the save; variflow/usage-rebuild repairs the index.
     */
    private function trackUsage(): void
    {
        $guard = static function (string $what, \Closure $fn): void {
            try {
                $fn();
            } catch (\Throwable $e) {
                Craft::error(sprintf('Variflow: updating the usage index after %s failed: %s', $what, $e->getMessage()), 'variflow');
            }
        };
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, function (ElementEvent $event) use ($guard): void {
            $guard('a save', fn () => $this->usage->elementSaved($event->element));
        });
        Event::on(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, function (ElementEvent $event) use ($guard): void {
            $guard('a delete', fn () => $this->usage->elementDeleted($event->element));
        });
        Event::on(Elements::class, Elements::EVENT_AFTER_RESTORE_ELEMENT, function (ElementEvent $event) use ($guard): void {
            $guard('a restore', fn () => $this->usage->elementRestored($event->element));
        });
    }

    /**
     * The save rule for drafts (Phase C3). Craft saves drafts without field validation, and
     * Drafts::applyDraft() doesn't validate either (the CP's Apply draft does), so code that
     * applies a draft could publish a value that isn't one of the field's choices. Refuse it, for
     * the draft's own Variflow fields and those in its Matrix blocks.
     */
    public static function guardDraft(ElementInterface $draft, int $depth = 0): void
    {
        $errors = [];
        foreach ($draft->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if ($field instanceof TokenField) {
                // Element::addError() stores "field:<handle>" errors under the handle.
                $before = count($draft->getErrors($field->handle));
                $field->validateChoice($draft);
                foreach (array_slice($draft->getErrors($field->handle), $before) as $error) {
                    $errors[] = sprintf('%s: %s', $field->name, $error);
                }
            } elseif ($depth < 4 && $field instanceof \craft\fields\Matrix) {
                foreach ($draft->getFieldValue($field->handle)->status(null)->all() as $nested) {
                    try {
                        self::guardDraft($nested, $depth + 1);
                    } catch (InvalidElementException $e) {
                        $errors[] = $e->getMessage();
                    }
                }
            }
        }
        if ($errors !== []) {
            throw new InvalidElementException($draft, implode(' ', $errors));
        }
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    /**
     * Optional auto-build, as EE's: on a signed-in, non-AJAX CP request, rebuild each site whose
     * token file changed. Never breaks the CP; the result shows as a notice.
     */
    private function autoBuild(): void
    {
        try {
            $request = Craft::$app->getRequest();
            if ($request->getIsAjax() || ! $request->getIsGet() || Craft::$app->getUser()->getIsGuest()) {
                return;
            }
            foreach (array_keys($this->siteConfigs->sites()) as $siteId) {
                $site = $this->siteConfigs->forSite($siteId);
                $result = $this->builds->autoBuild($site);
                if ($result === null) {
                    continue;
                }
                $session = Craft::$app->getSession();
                if ($result->ok()) {
                    $session->setNotice(sprintf('Variflow auto-build (%s): %s', $site->shortName, implode(' ', $result->messages)));
                } else {
                    $errors = $result->report === null ? 0 : count($result->report->errors());
                    $session->setError(sprintf('Variflow auto-build (%s) failed with %d error%s; the previous CSS is still live. Run php craft variflow/verify for details.', $site->shortName, $errors, $errors === 1 ? '' : 's'));
                }
            }
        } catch (\Throwable $e) {
            Craft::error('Variflow auto-build: ' . $e->getMessage(), 'variflow');
        }
    }
}
