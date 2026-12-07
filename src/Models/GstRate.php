<?php

namespace IFRS\Models;

use IFRS\Traits\ModelTablePrefix;
use IFRS\Traits\Segregating;
use Illuminate\Database\Eloquent\Model;

class GstRate extends Model
{
    use ModelTablePrefix;
    use Segregating;

    public $timestamps = false;

    protected $fillable = [
        'entity_id', 'hsn_sac', 'classification', 'rate', 'cess_rate', 'valid_from', 'valid_to',
    ];
}
