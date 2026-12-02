<?php

use App\Support\Csv;

it('neutralizes spreadsheet formulas but keeps plain numbers and phone numbers', function () {
    expect(Csv::safe(['=HYPERLINK("http://x","click")', '+cmd|calc', '-2+3+cmd', '@SUM(A1)', "\t=1", 'Juan', '+639171234567', '-5', '', null, 42]))
        ->toBe(["'=HYPERLINK(\"http://x\",\"click\")", "'+cmd|calc", "'-2+3+cmd", "'@SUM(A1)", "'\t=1", 'Juan', '+639171234567', '-5', '', null, 42]);
});
