<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Produit extends Model
{
    protected $table = 'produits';

    protected $primaryKey = 'id';

    public $timestamps = true;

    protected $fillable = [
        'nom',
        'prix',
        'stock',
    ];

    protected $guarded = [];
}
