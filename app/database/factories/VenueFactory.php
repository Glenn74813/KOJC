<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class VenueFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => 'KOJC Arena', 'address' => 'Davao City', 'approved_capacity' => 75000];
    }
}
