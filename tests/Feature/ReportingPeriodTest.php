<?php

use App\Models\User;

test('custom reporting ranges include up to one full year on every reporting page', function (string $path) {
    $this->actingAs(User::factory()->create());

    foreach ([
        ['2024-01-01', '2024-12-31', '2025-01-01'],
        ['2024-02-29', '2025-02-28', '2025-03-01'],
        ['2025-06-15', '2026-06-14', '2026-06-15'],
    ] as [$start, $lastDay, $tooLate]) {
        $this->get("{$path}?period=custom&date_from={$start}&date_to={$lastDay}")->assertOk();
        $this->getJson("{$path}?period=custom&date_from={$start}&date_to={$tooLate}")
            ->assertUnprocessable()->assertJsonValidationErrors('date_to');
    }

    $this->getJson("{$path}?preset=custom&date_from=2025-01-01&date_to=2026-01-01")
        ->assertUnprocessable()->assertJsonValidationErrors('date_to');
    $this->getJson("{$path}?period=custom&date_from=invalid&date_to=2025-01-01")
        ->assertUnprocessable()->assertJsonValidationErrors('date_from');
})->with(['/', '/breakdown', '/trends', '/budgets']);
