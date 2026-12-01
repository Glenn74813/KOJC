<?php

it('refuses requests through Cloudflare without the gateway key, and allows them with it', function () {
    $file = storage_path('framework/testing/gateway-key-'.getmypid());
    @mkdir(dirname($file), 0777, true);
    file_put_contents($file, "secret-key\n");
    config(['ems.cloudflare_gateway_key_file' => $file]);

    $this->get('/login')->assertOk(); // local request
    $this->get('/login', ['CF-Ray' => 'abc'])->assertForbidden();
    $this->get('/login', ['CF-Ray' => 'abc', 'X-EMS-Gateway-Key' => 'wrong'])->assertForbidden();
    $this->get('/login', ['CF-Ray' => 'abc', 'X-EMS-Gateway-Key' => 'secret-key'])->assertOk();
    $this->getJson('/api/device/v1/config', ['CF-Connecting-IP' => '1.2.3.4'])->assertForbidden();

    config(['ems.cloudflare_gateway_key_file' => $file.'-missing']);
    $this->get('/login', ['CF-Ray' => 'abc', 'X-EMS-Gateway-Key' => 'secret-key'])->assertForbidden();
    unlink($file);
});
