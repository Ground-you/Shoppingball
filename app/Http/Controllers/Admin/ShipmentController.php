<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Carrier;
use App\Models\Shipment;
use App\Support\AdminLog;
use App\Support\AdminPage;
use App\Support\StatusLabel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ShipmentController extends Controller
{
    /** 결제 후 이 기간 안에 발송하지 않으면 '출고 지연'으로 본다. */
    private const PREPARE_DAYS = 3;

    /** 발송 후 이 기간 안에 도착하지 않으면 '배송 지연'으로 본다. */
    private const TRANSIT_DAYS = 5;

    private const INCIDENTS = ['LOST' => '분실', 'DAMAGED' => '파손', 'FAILED' => '배송 실패', 'WRONG' => '오배송'];

    public function index(Request $request)
    {
        $tab = in_array($request->query('tab'), ['shipping', 'delayed', 'incident'], true) ? $request->query('tab') : 'all';
        $tabs = collect(['all' => '전체 배송', 'shipping' => '배송 중', 'delayed' => '지연', 'incident' => '사고·배송 실패'])
            ->map(fn ($label, $key) => ['label' => $label, 'href' => "/admin/shipments?tab=$key", 'active' => $tab === $key])->values()->all();

        $query = DB::table('shipments')->join('orders', 'orders.id', '=', 'shipments.order_id')->join('stores', 'stores.id', '=', 'shipments.store_id')->join('sellers', 'sellers.id', '=', 'stores.seller_id')
            ->leftJoin('carriers', 'carriers.id', '=', 'shipments.carrier_id')
            ->select('shipments.*', 'orders.order_number', 'orders.ordered_at', 'sellers.seller_name', 'sellers.id as seller_id', 'carriers.carrier_name')
            ->selectRaw('(select count(*) from shipment_incidents si where si.shipment_id = shipments.id and si.status = ?) as open_incidents', ['OPEN'])
            ->orderByDesc('shipments.id');

        $delayed = fn ($q) => $q->where(fn ($w) => $w->where(fn ($x) => $x->where('shipments.shipment_status', 'PREPARING')->where('orders.ordered_at', '<', now()->subDays(self::PREPARE_DAYS)))
            ->orWhere(fn ($x) => $x->where('shipments.shipment_status', 'SHIPPING')->where('shipments.dispatched_at', '<', now()->subDays(self::TRANSIT_DAYS)))
            ->orWhereNotNull('shipments.delay_reason'));

        if ($tab === 'shipping') {
            $query->where('shipments.shipment_status', 'SHIPPING');
        } elseif ($tab === 'delayed') {
            $query->where('shipments.shipment_status', '!=', 'DELIVERED');
            $delayed($query);
        } elseif ($tab === 'incident') {
            $query->whereExists(fn ($q) => $q->select(DB::raw(1))->from('shipment_incidents')->whereColumn('shipment_incidents.shipment_id', 'shipments.id'));
        }
        if ($request->filled('q')) {
            $term = '%'.addcslashes(trim($request->query('q')), '%_\\').'%';
            $query->where(fn ($q) => $q->where('orders.order_number', 'like', $term)->orWhere('shipments.tracking_number', 'like', $term)->orWhere('sellers.seller_name', 'ilike', $term));
        }
        if ($request->filled('status')) {
            $query->where('shipments.shipment_status', $request->query('status'));
        }

        $list = AdminPage::paginate($query, function ($s) {
            $late = $s->shipment_status === 'PREPARING' ? $s->ordered_at < now()->subDays(self::PREPARE_DAYS)
                : ($s->shipment_status === 'SHIPPING' && $s->dispatched_at && $s->dispatched_at < now()->subDays(self::TRANSIT_DAYS));

            return [
                'id' => $s->id, 'order' => $s->order_number, 'orderHref' => "/admin/orders/{$s->order_id}", 'seller' => $s->seller_name, 'sellerHref' => "/admin/sellers/{$s->seller_id}",
                'type' => ['OUTBOUND' => '출고', 'RETURN' => '반품 수거', 'EXCHANGE' => '교환 발송'][$s->shipment_type] ?? $s->shipment_type,
                'carrier' => $s->carrier_name ?: '-', 'tracking' => $s->tracking_number ?: '-',
                'status' => AdminPage::badge(StatusLabel::name('shipment', $s->shipment_status).($late || $s->delay_reason ? ' · 지연' : ''), $s->shipment_status === 'DELIVERED' ? 'ok' : ($late || $s->delay_reason ? 'bad' : 'info')),
                'dispatched' => AdminPage::date($s->dispatched_at) ?? '-', 'incident' => $s->open_incidents ? "접수 {$s->open_incidents}건" : '-', 'delay' => $s->delay_reason ?: '-',
                '_actions' => $this->actions($s),
            ];
        });

        return AdminPage::render('AdminList', [
            'section' => 'shipments', 'title' => '배송 관리', 'tabs' => $tabs,
            'subtitle' => '지연 기준: 결제 후 '.self::PREPARE_DAYS.'일 내 미발송, 발송 후 '.self::TRANSIT_DAYS.'일 내 미도착, 또는 판매자가 지연 사유를 입력한 건.',
            'filters' => [['name' => 'q', 'label' => '검색', 'placeholder' => '주문번호, 운송장, 판매자'], ['name' => 'status', 'label' => '배송 상태', 'type' => 'select', 'options' => AdminPage::options(['PREPARING' => '배송준비중', 'SHIPPING' => '상품발송', 'DELIVERED' => '상품도착'])]],
            'query' => $request->only(['tab', 'q', 'status']),
            'columns' => [['key' => 'order', 'label' => '주문', 'type' => 'link'], ['key' => 'seller', 'label' => '판매자', 'type' => 'link'], ['key' => 'type', 'label' => '구분'], ['key' => 'carrier', 'label' => '택배사'], ['key' => 'tracking', 'label' => '운송장'],
                ['key' => 'status', 'label' => '상태', 'type' => 'badge'], ['key' => 'dispatched', 'label' => '발송일'], ['key' => 'delay', 'label' => '지연 사유', 'type' => 'long'], ['key' => 'incident', 'label' => '사고']],
        ] + $list);
    }

    public function update(Request $request, Shipment $shipment)
    {
        $data = $request->validate(['carrier_id' => ['nullable', 'integer', 'exists:carriers,id'], 'tracking_number' => ['required', 'string', 'max:50']], ['tracking_number.required' => '운송장 번호를 입력해 주세요.']);
        $before = $shipment->tracking_number;
        $shipment->update(['carrier_id' => $data['carrier_id'] ?? $shipment->carrier_id, 'tracking_number' => $data['tracking_number']]);
        AdminLog::record('ORDER', '배송 정보 수정', $shipment, ($before ?: '없음').' → '.$data['tracking_number'], AdminLog::reason());

        return response()->json(['message' => '배송 정보를 수정했습니다.']);
    }

    public function incident(Request $request, Shipment $shipment)
    {
        $data = $request->validate(['kind' => ['required', 'in:'.implode(',', array_keys(self::INCIDENTS))], 'detail' => ['nullable', 'string', 'max:500']], ['kind.required' => '사고 유형을 선택해 주세요.']);
        DB::table('shipment_incidents')->insert(['shipment_id' => $shipment->id, 'kind' => $data['kind'], 'detail' => $data['detail'] ?? null, 'status' => 'OPEN', 'admin_account_id' => Auth::guard('admin')->id(), 'created_at' => now(), 'updated_at' => now()]);
        AdminLog::record('ORDER', '배송 사고 접수', $shipment, self::INCIDENTS[$data['kind']].' / '.($data['detail'] ?? ''), AdminLog::reason());

        return response()->json(['message' => '사고를 접수했습니다.']);
    }

    public function resolve(Request $request, int $incident)
    {
        $data = $request->validate(['resolution' => ['required', 'string', 'max:500']], ['resolution.required' => '처리 내용을 입력해 주세요.']);
        $row = DB::table('shipment_incidents')->where('id', $incident)->first();
        abort_unless($row, 404);
        DB::table('shipment_incidents')->where('id', $incident)->update(['status' => 'RESOLVED', 'resolution' => $data['resolution'], 'resolved_at' => now(), 'updated_at' => now()]);
        AdminLog::record('ORDER', '배송 사고 처리 완료', Shipment::query()->find($row->shipment_id), $data['resolution'], AdminLog::reason());

        return response()->json(['message' => '사고를 처리 완료로 바꿨습니다.']);
    }

    private function actions(object $s): array
    {
        $a = [];
        $a[] = ['label' => '운송장 수정', 'url' => "/admin/shipments/{$s->id}/update", 'reason' => true, 'fields' => [
            ['name' => 'carrier_id', 'label' => '택배사', 'type' => 'select', 'value' => (string) $s->carrier_id, 'options' => Carrier::query()->orderBy('id')->get()->map(fn ($c) => ['value' => (string) $c->id, 'label' => $c->carrier_name])->all()],
            ['name' => 'tracking_number', 'label' => '운송장 번호', 'value' => $s->tracking_number, 'required' => true]]];
        $a[] = ['label' => '사고 접수', 'url' => "/admin/shipments/{$s->id}/incident", 'fields' => [
            ['name' => 'kind', 'label' => '사고 유형', 'type' => 'select', 'required' => true, 'options' => collect(self::INCIDENTS)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values()->all()],
            ['name' => 'detail', 'label' => '내용', 'type' => 'textarea']]];
        foreach (DB::table('shipment_incidents')->where('shipment_id', $s->id)->where('status', 'OPEN')->get() as $i) {
            $a[] = ['label' => '사고 처리 완료 ('.self::INCIDENTS[$i->kind].')', 'url' => "/admin/shipment-incidents/{$i->id}/resolve", 'fields' => [['name' => 'resolution', 'label' => '처리 내용', 'type' => 'textarea', 'required' => true]]];
        }

        return $a;
    }
}
