<?php

use App\Support\PhoneNumber;

it('normalizes Philippine mobile numbers to E.164', function (string $input, ?string $expected) {
    expect(PhoneNumber::normalize($input))->toBe($expected);
})->with([
    ['09171234567', '+639171234567'],
    ['+639171234567', '+639171234567'],
    ['639171234567', '+639171234567'],
    ['9171234567', '+639171234567'],
    ['0917 123 4567', '+639171234567'],
    ['0917-123-4567', '+639171234567'],
    ['0817123456', null],
    ['12345', null],
    ['+6328123456', null],
]);

it('masks numbers for scanner phones', function () {
    expect(PhoneNumber::mask('+639171234567'))->toBe('0917***4567');
});
