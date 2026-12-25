<?php

/** B14.10 — MoH / DHIS2 export mapping. The payload exports under
 *  DHIS2's idScheme=CODE: every dataElement / categoryOptionCombo /
 *  orgUnit value is a CODE, and the deployment maps them onto its own
 *  ministry instance. `icd_map` and `combos.map` carry per-ministry
 *  UID overrides so a real DHIS2 deployment needs no code changes. */
return [

    // DHIS2 dataSet code this payload fills.
    'dataset' => env('DHIS2_DATASET', 'MOH_OPD_MONTHLY'),

    // Facility orgUnit code. Resolution order at runtime:
    //   this config → branch location's moh_code → branch.code.
    'org_unit' => env('DHIS2_ORG_UNIT'),

    // Morbidity dataElement code for ICD code X:
    //   icd_map['B54'] wins, else element_prefix . 'B54' → 'DX_B54'.
    'element_prefix' => 'DX_',
    'icd_map' => [
        // 'B54' => 'moh_dataelement_uid_here',
    ],

    // categoryOptionCombo code for an age-band × sex cell.
    //   {band} = AgeBands slug ('0_0', '1_4', '60P', 'UNKNOWN'),
    //   {sex}  = 'M' | 'F' | 'O'.
    //   Per-cell overrides: combos.map['<bandSlug>_<sex>'].
    //   'default' is the literal DHIS2 default COC used by indicators.
    'combos' => [
        'template' => 'AGE_{band}_{sex}',
        'map' => [
            // '0_0_M' => 'coc_uid_here',
        ],
        'default' => 'default',
    ],

    // OPD attendance summary dataElements (default COC).
    'indicators' => [
        'visits_total' => 'OPD_TOTAL',
        'visits_new' => 'OPD_NEW',
        'visits_revisit' => 'OPD_REVISIT',
        'visits_male' => 'OPD_M',
        'visits_female' => 'OPD_F',
        'visits_unknown_sex' => 'OPD_U',
    ],

    // Zero-valued morbidity dataValues are omitted — in DHIS2 an
    // absent value means "not reported", not "zero". Flip to emit
    // explicit zeros for the full band×sex row of each reported code.
    'emit_zeros' => false,
];
