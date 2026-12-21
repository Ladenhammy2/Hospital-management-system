<?php

namespace Database\Factories;

use App\Models\ConsultationNote;
use App\Models\ConsultationNoteAddendum;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class ConsultationNoteAddendumFactory extends Factory
{
    protected $model = ConsultationNoteAddendum::class;

    public function definition(): array
    {
        return [
            'consultation_note_id' => ConsultationNote::factory(),
            'author_id' => User::factory(),
            'note' => fake()->sentence(),
        ];
    }
}
