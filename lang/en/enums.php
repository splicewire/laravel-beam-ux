<?php

/*
 * This package's enum case labels (localization 23c), at beam's derived key for an enum case label (ruling 01 §2):
 * `beam-ux::enums.<Class with \ written />.cases.<Case>.label`, read by beam's SchemaText::enumCaseLabel() when the
 * schema generator emits `enumNames`. The English lines are UxType::label(), the values themselves: exactly what forms
 * and lists showed before.
 */
return [
    'Splicewire/Beam/Ux/Components/ComponentKind' => [
        'cases' => [
            'Authored' => ['label' => 'authored'],
            'Source' => ['label' => 'source'],
        ],
    ],
    'Splicewire/Beam/Ux/Type/UxType' => [
        'cases' => [
            'Layout' => ['label' => 'layout'],
            'Template' => ['label' => 'template'],
            'Page' => ['label' => 'page'],
            'Component' => ['label' => 'component'],
            'Theme' => ['label' => 'theme'],
        ],
    ],
];
