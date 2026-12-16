<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** ISO 3166-1 alpha-2 => demonym. */
    private const DEMONYMS = [
        'ad' => 'Andorran', 'ae' => 'Emirati', 'af' => 'Afghan',
        'ag' => 'Antiguan / Barbudan', 'ai' => 'Anguillan', 'al' => 'Albanian',
        'am' => 'Armenian', 'ao' => 'Angolan', 'aq' => 'Antarctic',
        'ar' => 'Argentine', 'as' => 'American Samoan', 'at' => 'Austrian',
        'au' => 'Australian', 'aw' => 'Aruban', 'ax' => 'Alandic',
        'az' => 'Azerbaijani', 'ba' => 'Bosnian', 'bb' => 'Barbadian',
        'bd' => 'Bangladeshi', 'be' => 'Belgian', 'bf' => 'Burkinabe',
        'bg' => 'Bulgarian', 'bh' => 'Bahraini', 'bi' => 'Burundian',
        'bj' => 'Beninese', 'bl' => 'Saint Barthelemy', 'bm' => 'Bermudian',
        'bn' => 'Bruneian', 'bo' => 'Bolivian', 'bq' => 'Dutch Caribbean',
        'br' => 'Brazilian', 'bs' => 'Bahamian', 'bt' => 'Bhutanese',
        'bv' => 'Bouvet Island', 'bw' => 'Motswana', 'by' => 'Belarusian',
        'bz' => 'Belizean', 'ca' => 'Canadian', 'cc' => 'Cocos Islander',
        'cd' => 'Congolese (DRC)', 'cf' => 'Central African', 'cg' => 'Congolese (Congo)',
        'ch' => 'Swiss', 'ci' => 'Ivorian', 'ck' => 'Cook Islander',
        'cl' => 'Chilean', 'cm' => 'Cameroonian', 'cn' => 'Chinese',
        'co' => 'Colombian', 'cr' => 'Costa Rican', 'cu' => 'Cuban',
        'cv' => 'Cape Verdean', 'cw' => 'Curacaoan', 'cx' => 'Christmas Islander',
        'cy' => 'Cypriot', 'cz' => 'Czech', 'de' => 'German',
        'dj' => 'Djiboutian', 'dk' => 'Danish', 'dm' => 'Dominican',
        'do' => 'Dominican Republic', 'dz' => 'Algerian', 'ec' => 'Ecuadorian',
        'ee' => 'Estonian', 'eg' => 'Egyptian', 'eh' => 'Sahrawi',
        'er' => 'Eritrean', 'es' => 'Spanish', 'et' => 'Ethiopian',
        'fi' => 'Finnish', 'fj' => 'Fijian', 'fk' => 'Falkland Islander',
        'fm' => 'Micronesian', 'fo' => 'Faroese', 'fr' => 'French',
        'ga' => 'Gabonese', 'gb' => 'British', 'gd' => 'Grenadian',
        'ge' => 'Georgian', 'gf' => 'French Guianese', 'gg' => 'Guernsey',
        'gh' => 'Ghanaian', 'gi' => 'Gibraltarian', 'gl' => 'Greenlandic',
        'gm' => 'Gambian', 'gn' => 'Guinean', 'gp' => 'Guadeloupean',
        'gq' => 'Equatorial Guinean', 'gr' => 'Greek', 'gs' => 'South Georgian',
        'gt' => 'Guatemalan', 'gu' => 'Guamanian', 'gw' => 'Bissau-Guinean',
        'gy' => 'Guyanese', 'hk' => 'Hong Konger', 'hm' => 'Heard Islander',
        'hn' => 'Honduran', 'hr' => 'Croatian', 'ht' => 'Haitian',
        'hu' => 'Hungarian', 'id' => 'Indonesian', 'ie' => 'Irish',
        'il' => 'Israeli', 'im' => 'Manx', 'in' => 'Indian',
        'io' => 'British Indian Ocean Territory', 'iq' => 'Iraqi', 'ir' => 'Iranian',
        'is' => 'Icelandic', 'it' => 'Italian', 'je' => 'Jersey',
        'jm' => 'Jamaican', 'jo' => 'Jordanian', 'jp' => 'Japanese',
        'ke' => 'Kenyan', 'kg' => 'Kyrgyzstani', 'kh' => 'Cambodian',
        'ki' => 'I-Kiribati', 'km' => 'Comorian', 'kn' => 'Kittitian / Nevisian',
        'kp' => 'North Korean', 'kr' => 'South Korean', 'kw' => 'Kuwaiti',
        'ky' => 'Caymanian', 'kz' => 'Kazakhstani', 'la' => 'Lao',
        'lb' => 'Lebanese', 'lc' => 'Saint Lucian', 'li' => 'Liechtensteiner',
        'lk' => 'Sri Lankan', 'lr' => 'Liberian', 'ls' => 'Basotho',
        'lt' => 'Lithuanian', 'lu' => 'Luxembourger', 'lv' => 'Latvian',
        'ly' => 'Libyan', 'ma' => 'Moroccan', 'mc' => 'Monegasque',
        'md' => 'Moldovan', 'me' => 'Montenegrin', 'mf' => 'Saint-Martinois',
        'mg' => 'Malagasy', 'mh' => 'Marshallese', 'mk' => 'Macedonian',
        'ml' => 'Malian', 'mm' => 'Burmese', 'mn' => 'Mongolian',
        'mo' => 'Macanese', 'mp' => 'Northern Marianan', 'mq' => 'Martiniquais',
        'mr' => 'Mauritanian', 'ms' => 'Montserratian', 'mt' => 'Maltese',
        'mu' => 'Mauritian', 'mv' => 'Maldivian', 'mw' => 'Malawian',
        'mx' => 'Mexican', 'my' => 'Malaysian', 'mz' => 'Mozambican',
        'na' => 'Namibian', 'nc' => 'New Caledonian', 'ne' => 'Nigerien',
        'nf' => 'Norfolk Islander', 'ng' => 'Nigerian', 'ni' => 'Nicaraguan',
        'nl' => 'Dutch', 'no' => 'Norwegian', 'np' => 'Nepali',
        'nr' => 'Nauruan', 'nu' => 'Niuean', 'nz' => 'New Zealander',
        'om' => 'Omani', 'pa' => 'Panamanian', 'pe' => 'Peruvian',
        'pf' => 'French Polynesian', 'pg' => 'Papua New Guinean',
        'ph' => 'Filipino', 'pk' => 'Pakistani', 'pl' => 'Polish',
        'pm' => 'Saint-Pierrais', 'pn' => 'Pitcairn Islander', 'pr' => 'Puerto Rican',
        'ps' => 'Palestinian', 'pt' => 'Portuguese', 'pw' => 'Palauan',
        'py' => 'Paraguayan', 'qa' => 'Qatari', 're' => 'Reunionese',
        'ro' => 'Romanian', 'rs' => 'Serbian', 'ru' => 'Russian',
        'rw' => 'Rwandan', 'sa' => 'Saudi Arabian', 'sb' => 'Solomon Islander',
        'sc' => 'Seychellois', 'sd' => 'Sudanese', 'se' => 'Swedish',
        'sg' => 'Singaporean', 'sh' => 'Saint Helenian', 'si' => 'Slovenian',
        'sj' => 'Svalbard', 'sk' => 'Slovak', 'sl' => 'Sierra Leonean',
        'sm' => 'Sammarinese', 'sn' => 'Senegalese', 'so' => 'Somali',
        'sr' => 'Surinamese', 'ss' => 'South Sudanese', 'st' => 'Sao Tomean',
        'sv' => 'Salvadoran', 'sx' => 'Sint Maartener', 'sy' => 'Syrian',
        'sz' => 'Swazi', 'tc' => 'Turks and Caicos Islander', 'td' => 'Chadian',
        'tf' => 'French Southern Territories', 'tg' => 'Togolese',
        'th' => 'Thai', 'tj' => 'Tajikistani', 'tk' => 'Tokelauan',
        'tl' => 'Timorese', 'tm' => 'Turkmen', 'tn' => 'Tunisian',
        'to' => 'Tongan', 'tr' => 'Turkish', 'tt' => 'Trinidadian / Tobagonian',
        'tv' => 'Tuvaluan', 'tw' => 'Taiwanese', 'tz' => 'Tanzanian',
        'ua' => 'Ukrainian', 'ug' => 'Ugandan',
        'um' => 'US Minor Outlying Islander', 'us' => 'American',
        'uy' => 'Uruguayan', 'uz' => 'Uzbekistani', 'va' => 'Vatican',
        'vc' => 'Vincentian', 've' => 'Venezuelan', 'vg' => 'British Virgin Islander',
        'vi' => 'US Virgin Islander', 'vn' => 'Vietnamese', 'vu' => 'Ni-Vanuatu',
        'wf' => 'Wallisian / Futunan', 'ws' => 'Samoan', 'ye' => 'Yemeni',
        'yt' => 'Mahoran', 'za' => 'South African', 'zm' => 'Zambian',
        'zw' => 'Zimbabwean',
    ];

    public function up(): void
    {
        // One nationality per ISO country so the registration dropdown
        // covers the whole world; countries already having a
        // nationality (the original 11) keep theirs.
        $companyId = DB::table('companies')->where('code', 'HQ')->value('id');

        $takenNames = DB::table('nationalities')->where('company_id', $companyId)->pluck('id', 'name');
        $coveredCountries = DB::table('nationalities')->where('company_id', $companyId)->pluck('country_id');

        $locations = DB::table('locations')
            ->where('company_id', $companyId)->where('level', 'country')
            ->pluck('id', 'code');

        $rows = [];
        $order = DB::table('nationalities')->where('company_id', $companyId)->max('display_order') ?? 0;

        foreach (self::DEMONYMS as $iso => $demonym) {
            $countryId = $locations[$iso] ?? null;
            if (! $countryId || $coveredCountries->contains($countryId) || $takenNames->has($demonym)) {
                continue;
            }
            $rows[] = [
                'company_id' => $companyId,
                'code' => $iso,
                'name' => $demonym,
                'country_id' => $countryId,
                'iso_code' => strtoupper($iso),
                'display_order' => ++$order,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            $takenNames[$demonym] = true;
        }

        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('nationalities')->insert($chunk);
        }
    }

    public function down(): void
    {
        DB::table('nationalities')->whereIn('code', array_keys(self::DEMONYMS))->delete();
    }
};
