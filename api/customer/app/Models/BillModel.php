<?php

namespace App\Models;

use CodeIgniter\Model;

class BillModel extends Model
{
    protected $table            = 'bills';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $allowedFields    = [
        'bill_refrence_number',
        'quotation_reference_number',
        'client_employee_id',
        'total_amount',
        'status',
        'url_call',
        'place_of_supply',
        'discount',
    ];

    public function getCompletedProjectBills(string $clientEmployeeId): array
    {
        // 1. Fetch bills joined with users and completed projects
        $bills = $this->select('
                bills.id,
                bills.bill_refrence_number,
                bills.quotation_reference_number,
                bills.client_employee_id,
                bills.total_amount,
                bills.status as bill_status,
                bills.created_at,
                bills.url_call,
                bills.place_of_supply,
                bills.discount,
                projects.project_id,
                projects.project_status,
                projects.project_start_date,
                projects.project_end_date,
                users.name as customer_name,
                users.email as customer_email,
                users.phone as customer_phone,
                users.address as customer_address,
                users.gstin as customer_gstin
            ')
            ->join('projects', 'projects.quotation_reference_number = bills.quotation_reference_number AND projects.client_employee_id = bills.client_employee_id', 'inner')
            ->join('users', 'users.client_employee_id = bills.client_employee_id', 'left')
            ->where('bills.client_employee_id', $clientEmployeeId)
            ->where('projects.project_status', 'Completed')
            ->orderBy('bills.created_at', 'DESC')
            ->findAll();

        if (empty($bills)) {
            return [];
        }

        // 2. Fetch all quotation line items for these bills
        $quotationRefs = array_unique(array_filter(array_column($bills, 'quotation_reference_number')));
        
        $itemModel = new QuotationItemModel();
        $items = !empty($quotationRefs) ? $itemModel->whereIn('quotation_reference_number', $quotationRefs)->findAll() : [];

        $groupedItems = [];
        foreach ($items as $item) {
            $groupedItems[$item['quotation_reference_number']][] = $item;
        }

        // 3. Attach items array to each bill
        foreach ($bills as &$bill) {
            $ref = $bill['quotation_reference_number'];
            $bill['items'] = $groupedItems[$ref] ?? [];
        }

        return $bills;
    }
}