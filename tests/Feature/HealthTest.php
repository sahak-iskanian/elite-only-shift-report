<?php

declare(strict_types=1);

it('reports healthy', function () {
    $this->get('/up')->assertOk();
});
