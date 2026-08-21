<?php

namespace App\Models;

use CodeIgniter\Model;

class QuotationItemModel extends Model
{
    protected $table            = 'quotation_products'; // Replace with your actual items table name
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $protectFields    = true;
    protected $allowedFields    = [
        'quotation_reference_number',
        'product_name',
        'quantity',
        'price',
        'gst',
        'total',
        'unit',
    ];

    protected $useTimestamps = false;
    protected $createdField  = 'created_at';
}