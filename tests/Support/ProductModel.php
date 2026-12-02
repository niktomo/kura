<?php

declare(strict_types=1);

namespace Kura\Tests\Support;

use Illuminate\Database\Eloquent\Model;

class ProductModel extends Model
{
    protected $table = 'products';

    public $timestamps = false;
}
