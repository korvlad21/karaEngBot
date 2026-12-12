<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class Player extends Model
{
    protected $primaryKey = 'chat_id';
    public $incrementing = false;
    public $timestamps = false;
    protected $fillable = ['chat_id', 'username'];
    protected $casts = ['question' => 'array', 'mistakes' => 'array'];
}
