<?php

test('the health check responds successfully', function () {
    $response = $this->get('/up');

    $response->assertOk();
});
