<?php

namespace App\Support;

/** Scan outcomes. Must match scanner/src/core/resultCodes.ts. */
final class ResultCode
{
    public const VALID = 'VALID';

    public const REENTRY_OK = 'REENTRY_OK';

    public const EXIT_OK = 'EXIT_OK';

    public const OVERRIDE_ADMITTED = 'OVERRIDE_ADMITTED';

    public const WRONG_GATE = 'WRONG_GATE';

    public const DUPLICATE = 'DUPLICATE';

    public const DENIED_SIGNATURE = 'DENIED_SIGNATURE';

    public const DENIED_WRONG_EVENT = 'DENIED_WRONG_EVENT';

    public const DENIED_STATUS = 'DENIED_STATUS';

    public const DENIED_EXPIRED = 'DENIED_EXPIRED';

    public const DENIED_UNKNOWN = 'DENIED_UNKNOWN';

    public const DENIED_GATE_INACTIVE = 'DENIED_GATE_INACTIVE';

    public const DENIED_LEASE_EXPIRED = 'DENIED_LEASE_EXPIRED';

    public const DENIED_NO_GATE = 'DENIED_NO_GATE';

    public const ADMITTING = [self::VALID, self::REENTRY_OK, self::OVERRIDE_ADMITTED];

    public const ALL = [
        self::VALID, self::REENTRY_OK, self::EXIT_OK, self::OVERRIDE_ADMITTED, self::WRONG_GATE, self::DUPLICATE,
        self::DENIED_SIGNATURE, self::DENIED_WRONG_EVENT, self::DENIED_STATUS, self::DENIED_EXPIRED, self::DENIED_UNKNOWN,
        self::DENIED_GATE_INACTIVE, self::DENIED_LEASE_EXPIRED, self::DENIED_NO_GATE,
    ];

    /** manual_code = ticket code typed on the scan screen; group_list = admitted from the list shown after scanning a group's ticket */
    public const INPUT_METHODS = ['camera_qr', 'camera_code128', 'hid', 'manual_code', 'manual_lookup', 'kiosk', 'group_list'];
}
