<?php

it('jádro výpočtu volných časů se nevětví podle druhu termínu', function () {
    $code = file_get_contents(__DIR__.'/../../app/Domain/Calendar/Availability.php');
    expect($code)->not->toContain('AppointmentKind::Survey', 'AppointmentKind::Work', "'survey'", "'work'");
});
