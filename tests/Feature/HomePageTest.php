<?php

declare(strict_types=1);

it('serves the single-page shell', function () {
    $this->withoutVite();

    $this->get('/')->assertOk()->assertSee('id="root"', escape: false);
});
