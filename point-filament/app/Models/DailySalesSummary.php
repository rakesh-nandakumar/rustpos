<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailySalesSummary extends Model
{
    protected $table = 'daily_sales_summary';
    
    protected $fillable = [
        'id', 'date', 'total_sales', 'total_discount', 'total_vat',
        'invoice_count', 'total_paid', 'total_due', 'tenant_id'
    ];
    
    public $timestamps = false;
    
    public $incrementing = false;
    
    protected $casts = [
        'date' => 'date',
        'total_sales' => 'decimal:2',
        'total_discount' => 'decimal:2',
        'total_vat' => 'decimal:2',
        'invoice_count' => 'integer',
        'total_paid' => 'decimal:2',
    ];
    
    // Remove global scopes - this is a view, not a real table
    protected static function boot()
    {
        parent::boot();
        static::addGlobalScope('no_scopes', function ($query) {
            // No scopes for views
        });
    }
}
