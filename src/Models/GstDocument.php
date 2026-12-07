<?php

namespace IFRS\Models;

use IFRS\Traits\ModelTablePrefix;
use IFRS\Traits\Segregating;
use Illuminate\Database\Eloquent\Model;

class GstDocument extends Model
{
    use ModelTablePrefix;
    use Segregating;

    public $timestamps = false;

    protected $casts = ['details' => 'array', 'irp_response' => 'array'];
}
