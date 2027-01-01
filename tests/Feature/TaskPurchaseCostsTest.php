<?php

namespace Tests\Feature;

use App\Models\{Customer, FinancialDocument, Quotation, Setting, SupportRequest, Task};
use App\Support\TaskPurchaseCosts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TaskPurchaseCostsTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
    }

    private function operation(string $order, array $request = [], array $finance = []): void
    {
        $id = (string) Str::ulid();
        Setting::create(['id'=>'_ops_request:'.$id, 'value'=>$request + [
            'id'=>$id,'taskId'=>'T/1','ownerId'=>'buyer','orderNo'=>$order,'type'=>'purchase',
            'status'=>'active','financeStatus'=>'purchased',
        ]]);
        Setting::create(['id'=>'_ops_finance:'.$id, 'value'=>$finance + [
            'id'=>$id,'officerId'=>'buyer','status'=>'purchased','currency'=>'SYP','chosen'=>1,'recommendation'=>0,
            'quotes'=>[['supplier'=>'private','amount'=>'999'],['amount'=>'120.01','quotedAmount'=>'121.00']],
            'history'=>[['action'=>'purchased','amount'=>'120.01']],
        ]]);
    }

    private function step(string $id, ?string $parentId, array $data = [], ?string $client = '7', ?string $order = null): void
    {
        Task::create(['id'=>$id, 'parent_id'=>$parentId, 'customer_id'=>$client, 'quotation_id'=>$order,
            'data'=>$data + ['parentTaskId'=>$parentId, 'customerId'=>$client, 'salesOrderId'=>null]]);
    }

    public function test_pricing_groups_only_its_own_steps_with_exact_totals_and_numeric_ids(): void
    {
        Customer::create(['id'=>'7', 'data'=>['name'=>'Client']]);
        $this->step('410', null, ['pricingStatus'=>'open']);
        $this->step('411', '410', ['pricingStatus'=>'pending']);
        $this->step('412', null, ['parentTaskId'=>411, 'customerId'=>7], null);
        $this->step('413', '412', ['parentTaskId'=>null]);
        $this->step('414', '410', ['pricingStatus'=>'approved']);
        $this->operation('PARENT', ['taskId'=>'410']);
        $this->operation('SIBLING', ['taskId'=>'414']);
        $this->operation('PR-03', ['taskId'=>411]);
        $this->operation('PR-01', ['taskId'=>'412'], ['currency'=>'JOD', 'chosen'=>0, 'quotes'=>[['amount'=>'1.999']]]);
        $this->operation('PR-02', ['taskId'=>413]);
        SupportRequest::create(['id'=>'57', 'task_id'=>'413', 'data'=>[
            'type'=>'purchase', 'taskId'=>413, 'requestNo'=>'LEGACY', 'operation18'=>[
                'phase'=>'completed', 'approval'=>['quote'=>['currency'=>'JOD', 'supplierId'=>'s']],
            ],
        ]]);
        foreach ([1, 3] as $minor) {
            FinancialDocument::create(['id'=>'doc-'.$minor, 'data'=>[
                'kind'=>'vendor', 'sourceId'=>57, 'currency'=>'JOD', 'partyId'=>'s', 'total'=>$minor, 'status'=>'posted',
            ]]);
        }
        $expected = ['count'=>4, 'totals'=>[['currency'=>'JOD','amount'=>'2.003'], ['currency'=>'SYP','amount'=>'240.02']],
            'references'=>['LEGACY','PR-01','PR-02','PR-03']];
        $this->assertSame([], TaskPurchaseCosts::forPricing([]));
        $this->assertSame([411=>$expected], TaskPurchaseCosts::forPricing(['411', 411, 'missing']));
        $this->assertSame(['PR-03'], TaskPurchaseCosts::summaries([411])[411]['references']);
        $together = TaskPurchaseCosts::forPricing([410, 411, 414]);
        $this->assertSame($expected, $together[411]);
        $this->assertSame(['PARENT'], $together[410]['references']);
        $this->assertSame(['SIBLING'], $together[414]['references']);
    }

    public function test_pricing_stops_at_independent_units_or_conflicting_customer_order_package_and_parent_links(): void
    {
        foreach (['7', '8'] as $id) Customer::create(['id'=>$id, 'data'=>['name'=>'Same name']]);
        Quotation::create(['id'=>'order', 'customer_id'=>'7', 'data'=>['status'=>'order']]);
        $this->step('root', null, ['pricingStatus'=>'pending']);
        $this->step('step', 'root', ['customerPackageId'=>null]);
        $this->operation('VALID', ['taskId'=>'step']);
        foreach (['open', 'pending', 'approved', 'free', 'sales_order'] as $status) {
            $this->step($status, 'root', ['pricingStatus'=>$status]);
            $this->step($status.'-leaf', $status);
            $this->operation($status, ['taskId'=>$status.'-leaf']);
        }
        $this->step('other-client', 'root', [], '8');
        $this->step('missing-client', 'root', [], null);
        $this->step('conflict', 'root', ['customerId'=>'8']);
        $this->step('package', 'root', ['customerPackageId'=>'PKG']);
        $this->step('order-json', 'root', ['salesOrderId'=>'order']);
        $this->step('order-sql', 'root', [], '7', 'order');
        $this->step('wrong-parent', 'root', ['parentTaskId'=>'package']);
        foreach (['other-client', 'missing-client', 'conflict', 'package', 'order-json', 'order-sql', 'wrong-parent'] as $blocked) {
            $this->step($blocked.'-leaf', $blocked);
            $this->operation($blocked, ['taskId'=>$blocked]);
            $this->operation($blocked.'-leaf', ['taskId'=>$blocked.'-leaf']);
        }
        $this->assertSame(['VALID'], TaskPurchaseCosts::forPricing(['root'])['root']['references']);
    }

    public function test_wide_trees_are_read_in_batches_and_a_cycle_never_recharges_the_root(): void
    {
        Customer::create(['id'=>'7', 'data'=>['name'=>'Client']]);
        $this->step('root', null, ['parentTaskId'=>'leaf-1']);
        $rows = [];
        foreach (range(1, 305) as $i) {
            $rows[] = ['id'=>'leaf-'.$i, 'parent_id'=>'root', 'customer_id'=>'7', 'data'=>'{}'];
        }
        foreach (array_chunk($rows, 100) as $chunk) Task::insert($chunk);
        $this->step('end', 'leaf-305');
        foreach (['root', 'leaf-1', 'leaf-305', 'end'] as $id) $this->operation($id, ['taskId'=>$id]);
        DB::enableQueryLog();
        try {
            $result = TaskPurchaseCosts::forPricing(['root']);
            $this->assertLessThan(20, count(DB::getQueryLog()));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertSame(['end', 'leaf-1', 'leaf-305', 'root'], $result['root']['references']);
        $this->assertSame('480.04', $result['root']['totals'][0]['amount']);
    }

    public function test_only_recorded_purchase_amounts_are_summed_once_in_their_own_currency(): void
    {
        $this->operation('PR-02', ['status'=>'done','transferred'=>true,'transferSnapshot'=>['type'=>'logistics']]);
        $this->operation('PR-01');
        $this->operation('PR-03', ['status'=>'failed'], ['currency'=>'JOD','chosen'=>0,'quotes'=>[['amount'=>'1.019']]]);
        $this->operation('PR-04', ['taskId'=>'T/2'], ['currency'=>'USD']);
        $this->operation('PR-05', ['taskId'=>'Other']);
        $this->assertSame([], TaskPurchaseCosts::summaries([]));
        $result = TaskPurchaseCosts::summaries(['T/1','T/2','T/1','Missing']);
        $this->assertCount(2, $result);
        $this->assertSame(['count'=>3,'totals'=>[
            ['currency'=>'JOD','amount'=>'1.019'],['currency'=>'SYP','amount'=>'240.02']],
            'references'=>['PR-01','PR-02','PR-03']], $result['T/1']);
        $this->assertSame(['count'=>1,'totals'=>[['currency'=>'USD','amount'=>'120.01']],
            'references'=>['PR-04']], $result['T/2']);
    }

    public function test_approval_or_delivery_alone_and_unreconciled_records_are_excluded(): void
    {
        foreach (['approved','pending','rejected','revision'] as $status) {
            $this->operation($status, ['financeStatus'=>$status], ['status'=>$status]);
        }
        $this->operation('done', ['status'=>'done','financeStatus'=>'approved'], ['status'=>'approved']);
        $this->operation('failed', ['status'=>'failed','financeStatus'=>'approved'], ['status'=>'approved']);
        $this->operation('cancelled', ['status'=>'cancelled']);
        $this->operation('mismatch', [], ['status'=>'approved']);
        $this->operation('wrong buyer', [], ['officerId'=>'other']);
        $this->operation('invalid choice', [], ['chosen'=>4]);
        $this->operation('wrong type', ['type'=>'logistics']);
        $this->operation('unlinked', ['taskId'=>'']);
        $this->assertSame([], TaskPurchaseCosts::summaries(['T/1','']));
    }

    public function test_only_matching_posted_legacy_supplier_bills_count_and_partial_bills_do_not_duplicate_orders(): void
    {
        Task::create(['id'=>'T/1','data'=>['title'=>'test']]);
        foreach (['old','r24','cancelled','no-bill'] as $id) {
            SupportRequest::create(['id'=>$id,'task_id'=>'T/1','data'=>[
                'type'=>'purchase','taskId'=>'T/1','requestNo'=>'REQ-'.$id,'operation18'=>[
                    'phase'=>$id==='cancelled'?'cancelled':'completed','paidAmount'=>777,
                    'approval'=>['quote'=>['currency'=>'SYP','supplierId'=>'s'],'total'=>['total'=>800]]
                        + ($id==='r24'?[]:['id'=>'sign']),
                ],
            ]]);
        }
        foreach ([[], ['total'=>120], ['sourceId'=>'r24','approvalId'=>null],
            ['status'=>'cancelled'], ['status'=>'draft'], ['kind'=>'employee'], ['partyId'=>'wrong'],
            ['approvalId'=>'changed'], ['sourceId'=>'cancelled'], ['currency'=>'USD']] as $i=>$bill) {
            FinancialDocument::create(['id'=>'document-'.$i,'data'=>$bill + [
                'kind'=>'vendor','sourceId'=>'old','currency'=>'SYP','partyId'=>'s','approvalId'=>'sign',
                'total'=>1234,'status'=>'posted',
            ]]);
        }
        $this->operation('PR-1');
        $this->assertSame(['T/1'=>['count'=>3,'totals'=>[['currency'=>'SYP','amount'=>'145.89']],
            'references'=>['PR-1','REQ-old','REQ-r24']]], TaskPurchaseCosts::summaries(['T/1','T/1']));
    }
}
