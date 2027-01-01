<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

covers(User::class);

uses(TestCase::class);

test('masked n code keeps the first three and last two digits of a ten digit code', function () {
    $user = new User(['n_code' => '1234567890']);

    expect($user->maskedNCode())->toBe('123*****90');
});

test('masked n code preserves leading zeros as a string', function () {
    $user = new User(['n_code' => '0012345678']);

    expect($user->maskedNCode())->toBe('001*****78');
});

test('masked n code masks every digit when the code is five characters or shorter', function () {
    $five = new User(['n_code' => '12345']);
    $four = new User(['n_code' => '1234']);

    expect($five->maskedNCode())->toBe('*****');
    expect($four->maskedNCode())->toBe('****');
});

test('masked n code switches to the partial mask as soon as the code is longer than five characters', function () {
    $user = new User(['n_code' => '123456']);

    expect($user->maskedNCode())->toBe('123*56');
});
