<?php

namespace BisonDigital\Variflow\Craft\controllers;

use BisonDigital\Variflow\Craft\fields\TokenField;
use BisonDigital\Variflow\Platform\Field\ChoiceSet;
use BisonDigital\Variflow\Platform\Field\FieldSettings;
use craft\web\Controller;
use yii\web\Response;

/**
 * The Variflow Token field's settings preview (Phase C3, EE's "N tokens match"): the choices the
 * posted filters give in the live build, so the settings form can show them and offer them as
 * the default without saving.
 */
class FieldController extends Controller
{
    public function actionPreview(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requireAdmin(false);

        $posted = (array) $this->request->getBodyParam('settings', []);
        $field = new TokenField();
        $settings = FieldSettings::fromArray([
            'mode' => $posted['mode'] ?? 'scheme',
            'allowed_schemes' => $posted['allowedSchemes'] ?? null,
            'tiers' => $posted['tiers'] ?? [],
            'types' => $posted['types'] ?? [],
            'groups' => $posted['groups'] ?? '',
            'explicit' => $posted['explicit'] ?? '',
            'component' => $posted['component'] ?? '',
            'motion_kind' => $posted['motionKind'] ?? '',
            'default' => '',
            'display' => $posted['display'] ?? '',
            // A lightswitch that's off posts ''.
            'hide_deprecated' => in_array($posted['hideDeprecated'] ?? '1', ['', '0', 'n'], true) ? 'n' : 'y',
        ]);
        $manifest = $field->manifest(null);
        if ($manifest === null) {
            return $this->asJson(['built' => false, 'count' => 0, 'choices' => [], 'problems' => []]);
        }
        $choices = ChoiceSet::for($settings, $manifest, $settings->hideDeprecated)->choices;

        return $this->asJson([
            'built' => true,
            'count' => count($choices),
            'choices' => array_map(fn (array $c) => ['ref' => (string) $c['ref'], 'label' => (string) $c['label'], 'deprecated' => (bool) ($c['deprecated'] ?? false)], $choices),
            'problems' => $settings->problems($manifest),
        ]);
    }
}
