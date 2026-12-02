<?php

it('sends browser hardening headers on pages and APIs', function () {
    foreach (['/', '/login', '/api/device/v1/config'] as $url) {
        $r = $this->get($url);
        expect($r->headers->get('X-Frame-Options'))->toBe('DENY')
            ->and($r->headers->get('X-Content-Type-Options'))->toBe('nosniff')
            ->and($r->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'")
            ->and($r->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin')
            ->and($r->headers->has('Strict-Transport-Security'))->toBeFalse(); // only over HTTPS in production
    }
});
