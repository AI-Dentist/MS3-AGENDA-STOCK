<?php

use App\Providers\AppServiceProvider;
use App\Providers\DynamoDbServiceProvider;
use App\Providers\S3ServiceProvider;

return [
    AppServiceProvider::class,
    DynamoDbServiceProvider::class,
    S3ServiceProvider::class,
];
