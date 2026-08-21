<?php

namespace App\Models;

use CodeIgniter\Model;

class QuotationModel extends Model
{
    protected $table            = 'quotations'; // Replace with your actual table name if different
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $protectFields    = true;
    protected $allowedFields    = [
        'quotation_reference_number',
        'client_employee_id',
        'additional_offer',
        'total_amount',
        'quotation_date',
        'url_call',
        'quotation_for',
        'quotation_status',
    ];

    protected $useTimestamps = false;
    protected $createdField  = 'created_at';

    /**
     * Fetch quotations with all nested item details for a specific client_employee_id
     */
    public function getQuotationsWithItemsByEmployee(string $clientEmployeeId): array
    {
        // 1. Fetch all parent quotations for the employee
        $quotations = $this->where('client_employee_id', $clientEmployeeId)
                           ->orderBy('created_at', 'DESC')
                           ->findAll();

        if (empty($quotations)) {
            return [];
        }

        // 2. Extract reference numbers
        $refNumbers = array_column($quotations, 'quotation_reference_number');

        // 3. Query all quotation item details matching the reference numbers
        $itemModel = new QuotationItemModel();
        $items = $itemModel->whereIn('quotation_reference_number', $refNumbers)
                           ->findAll();

        // 4. Group items by quotation_reference_number
        $groupedItems = [];
        foreach ($items as $item) {
            $groupedItems[$item['quotation_reference_number']][] = $item;
        }

        // 5. Attach item details to their respective quotation
        foreach ($quotations as &$quotation) {
            $ref = $quotation['quotation_reference_number'];
            $quotation['items'] = $groupedItems[$ref] ?? [];
        }

        return $quotations;
    }
}