<?php
namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

class Admin extends Authenticatable
{
 protected $table = 'campaign_admins';
 protected $fillable = ['email','password'];
 protected $hidden = ['password','remember_token'];
}
