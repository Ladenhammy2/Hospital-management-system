<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A4.x — Patient demographics master placeholders.
 *
 * Each master gets its own route gated by its spec page key
 * (routes/web.php loops over MASTERS); the real CRUD pages
 * will replace these one master at a time.
 */
class MasterPageController extends Controller
{
    /** @var array<string, array{key: string, title: string, blurb: string}> */
    public const MASTERS = [
        'marital-status' => [
            'key' => 'A4.3', 'title' => 'Marital Status',
            'blurb' => 'Single, Married, Divorced, Widowed, Separated, Unknown.',
        ],
        'blood-groups' => [
            'key' => 'A4.4', 'title' => 'Blood Group',
            'blurb' => 'ABO and Rh groups with receive-from / donate-to references for the blood bank.',
        ],
        'religion' => [
            'key' => 'A4.5', 'title' => 'Religion',
            'blurb' => 'Patient religion, used for hospital services and statistics.',
        ],
        'occupations' => [
            'key' => 'A4.6', 'title' => 'Occupation',
            'blurb' => 'Patient occupations for demographics and occupational health statistics.',
        ],
        'education-levels' => [
            'key' => 'A4.7', 'title' => 'Education Level',
            'blurb' => 'Highest education completed, ranked lowest to highest for analysis.',
        ],
        'nationalities' => [
            'key' => 'A4.8', 'title' => 'Nationality',
            'blurb' => 'Patient nationalities with ISO country codes.',
        ],
        'ethnic-groups' => [
            'key' => 'A4.9', 'title' => 'Ethnic Group / Tribe',
            'blurb' => 'Ethnic or tribal group for demographics — optional at registration where sensitive.',
        ],
        'languages' => [
            'key' => 'A4.10', 'title' => 'Languages',
            'blurb' => 'Languages spoken by patients and available for messages and prints.',
        ],
        'relationship-types' => [
            'key' => 'A4.12', 'title' => 'Relationship Types',
            'blurb' => 'Patient-to-contact relationships: Spouse, Parent, Child, Sibling, Guardian, Friend.',
        ],
        'id-types' => [
            'key' => 'A4.13', 'title' => 'ID Types',
            'blurb' => 'Identity documents accepted at registration: National ID, Passport, Refugee ID, etc.',
        ],
        'referral-sources' => [
            'key' => 'A4.15', 'title' => 'Referral Sources',
            'blurb' => 'How the patient came to the hospital: Self, Facility, Doctor, NGO, CHW, Police, Other.',
        ],
        'referring-facilities' => [
            'key' => 'A4.16', 'title' => 'Referring Facilities / Doctors',
            'blurb' => 'External facilities and doctors who refer patients in or receive referrals out.',
        ],
    ];

    public function show(Request $request): Response
    {
        $slug = (string) $request->route('slug');
        $master = self::MASTERS[$slug] ?? abort(404);

        return Inertia::render('Masters/Index', [
            'master' => ['slug' => $slug] + $master,
        ]);
    }
}
