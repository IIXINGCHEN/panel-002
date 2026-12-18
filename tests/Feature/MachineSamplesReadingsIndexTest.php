<?php

use Illuminate\Support\Facades\Schema;

test('machine samples have an index on machine and time that carries the readings, so the machine page reads a month of traffic without visiting every table page', function () {
    expect(Schema::hasIndex('machine_samples', 'machine_samples_machine_id_ts_readings_index'))->toBeTrue();
});
