<?php

namespace Tests\Unit;

use App\Models\Lembur;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LemburDurationTest extends TestCase
{
    #[DataProvider('durations')]
    public function test_calculates_overtime_duration(?string $start, ?string $finish, float $hours): void
    {
        $lembur = new Lembur(['jam_mulai' => $start, 'jam_selesai' => $finish]);

        $this->assertEqualsWithDelta($hours, $lembur->durasi_jam, 0.00001);
    }

    public static function durations(): array
    {
        return [
            'crosses midnight' => ['21:00:00', '00:00:00', 3.0],
            'crosses midnight with minutes' => ['21:05', '00:00', 175 / 60],
            'same day' => ['18:00:00', '20:30:00', 2.5],
            'still in progress' => ['21:00:00', null, 0.0],
            'same time' => ['21:00:00', '21:00:00', 0.0],
        ];
    }
}
