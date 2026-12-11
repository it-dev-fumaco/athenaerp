<?php

namespace App\Http\Controllers;

use App\Constants\DocStatus;
use App\Constants\StockEntryConstants;
use App\Constants\WarehouseConstants;
use App\Http\Helpers\ApiResponse;
use App\Http\Helpers\SafePath;
use App\Models\AssignedWarehouses;
use App\Models\AthenaTransaction;
use App\Models\BeginningInventory;
use App\Models\ConsignmentInventoryAuditReport;
use App\Models\ConsignmentSalesReportDeadline;
use App\Models\ConsignmentStockEntry;
use App\Models\Customer;
use App\Models\DeliveryNote;
use App\Models\DeliveryNoteItem;
use App\Models\DepartmentWithPriceAccess;
use App\Models\Item;
use App\Models\ItemGroup;
use App\Models\ItemImages;
use App\Models\ItemPrice;
use App\Models\ItemSupplier;
use App\Models\ItemVariantAttribute;
use App\Models\LandedCostVoucher;
use App\Models\MaterialRequest;
use App\Models\MESProductionOrder;
use App\Models\PackedItem;
use App\Models\PackingSlip;
use App\Models\PackingSlipItem;
use App\Models\ProductBundle;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceiptItem;
use App\Models\SalesOrder;
use App\Models\Singles;
use App\Models\StockEntry;
use App\Models\StockEntryDetail;
use App\Models\StockLedgerEntry;
use App\Models\StockReservation;
use App\Models\UOMConversionDetail;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseUsers;
use App\Models\WorkOrder;
use App\Models\WorkOrderItem;
use App\Pipelines\IndexPipeline;
use App\Services\ConsignmentDashboardService;
use App\Services\CutoffDateService;
use App\Services\Main\PendingStePsStatusService;
use App\Services\Main\StockEntryCountService;
use App\Traits\ERPTrait;
use App\Traits\GeneralTrait;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

class MainController extends Controller
{
    use ERPTrait, GeneralTrait;

    public function __construct(
        private readonly ConsignmentDashboardService $consignmentDashboardService,
        private readonly StockEntryCountService $stockEntryCountService,
        private readonly PendingStePsStatusService $pendingStePsStatusService,
    ) {}

    public function allowedParentWarehouses()
    {
        return Auth::user()->allowedParentWarehouses();
    }

    public function getCutoffDate($transactionDate)
    {
        return app(CutoffDateService::class)->getCutoffPeriod($transactionDate);
    }

    public function getApiHeaders()
    {
        return [
            'Content-Type' => 'application/json',
            'Authorization' => 'token '.config('services.erp.api_key').':'.config('services.erp.api_secret_key'),
            'Accept-Language' => 'en',
        ];
    }

    public function index(Request $request, IndexPipeline $indexPipeline)
    {
        $passable = (object) [
            'updateReservationStatus' => fn () => $this->updateReservationStatus(),
            'getConsignmentDashboardView' => fn () => $this->viewConsignmentDashboard(),
        ];

        return $indexPipeline->run($passable);
    }

    public function viewConsignmentDashboard()
    {
        $viewData = $this->consignmentDashboardService->getDashboardViewData();

        return view('consignment.index_consignment_supervisor', $viewData);
    }

    public function recentlyReceivedItems(Request $request)
    {
        $allowedWarehouses = $this->getAllowedWarehouseIds();

        $list = PurchaseReceiptItem::query()
            ->from('tabPurchase Receipt Item as item')
            ->join('tabPurchase Receipt as parent', 'parent.name', 'item.parent')
            ->whereIn('item.warehouse', $allowedWarehouses)
            ->where('item.docstatus', 1)
            ->whereDate('parent.posting_date', '>', now()->subDays(7)->startOfDay())
            ->select('parent.name', 'item.item_code', 'item.description', 'item.image', 'item.warehouse', 'item.qty', 'item.uom', 'item.creation', 'parent.posting_date', 'parent.posting_time', 'parent.owner')
            ->orderBy('parent.posting_date', 'desc')
            ->paginate(10);

        $itemImages = ItemImages::whereIn('parent', collect($list->items())->pluck('item_code'))->get();
        $itemImage = collect($itemImages)->groupBy('parent');

        return view('tbl_recently_received_items', compact('itemImage', 'list'));
    }

    public function reserved_qty(Request $request)
    {
        $reservedQty = StockReservation::select('item_code', 'warehouse', 'reserve_qty')->get();

        return view('index', compact('reservedQty'));
    }

    public function countSteForIssue($purpose)
    {
        return $this->stockEntryCountService->countSteForIssue(
            $purpose,
            $this->getAllowedWarehouseIds()
        );
    }

    public function countPsForIssue()
    {
        return $this->stockEntryCountService->countPsForIssue($this->getAllowedWarehouseIds());
    }

    public function userAllowedWarehouse($user)
    {
        return User::getAllowedWarehouseIdsFor($user);
    }

    public function getMrSalesReturn()
    {
        $user = Auth::user()->frappe_userid;
        $allowedWarehouses = $this->getAllowedWarehouseIds();

        // $drSalesReturn = DeliveryNote::with('items')->whereHas('items', function ($item) use ($allowedWarehouses){
        //         $item->whereIn('warehouse', $allowedWarehouses)->select('parent', 'name', 'item_code', 'description', 'qty', 'item_status');
        //     })->where('docstatus', 0)->where('is_return', 1)
        //     ->select('name', 'reference', 'customer', 'owner', 'creation')
        //     ->orderByRaw("FIELD(dni.item_status, 'For Checking', 'For Return', 'Returned') ASC")->get();

        // Remove

        $drSalesReturn = DeliveryNote::query()
            ->from('tabDelivery Note as dn')
            ->join('tabDelivery Note Item as dni', 'dn.name', 'dni.parent')
            ->where('dn.docstatus', DocStatus::DRAFT)
            ->where('is_return', 1)
            ->whereIn('dni.warehouse', $allowedWarehouses)
            ->select('dni.name as c_name', 'dn.name', 'dni.warehouse', 'dni.item_code', 'dni.description', 'dni.qty', 'dn.reference', 'dni.item_status', 'dn.customer', 'dn.owner', 'dn.creation')
            ->orderBy('dn.creation', 'desc')
            ->orderByRaw("FIELD(dni.item_status, 'For Checking', 'For Return', 'Returned') ASC")
            ->get();

        $mrSalesReturn = StockEntry::query()
            ->from('tabStock Entry as ste')
            ->join('tabStock Entry Detail as sted', 'ste.name', 'sted.parent')
            ->where('ste.docstatus', DocStatus::DRAFT)
            ->where('ste.purpose', StockEntryConstants::PURPOSE_MATERIAL_RECEIPT)
            ->where('ste.receive_as', StockEntryConstants::RECEIVE_AS_SALES_RETURN)
            ->whereIn('sted.t_warehouse', $allowedWarehouses)
            ->select('sted.name as stedname', 'ste.name', 'sted.t_warehouse', 'sted.item_code', 'sted.description', 'sted.transfer_qty', 'ste.sales_order_no', 'sted.status', 'ste.so_customer_name', 'sted.owner', 'ste.creation')
            ->orderBy('ste.creation', 'desc')
            ->orderByRaw("FIELD(sted.status, 'For Checking', 'For Return', 'Returned') ASC")
            ->get();

        $consignmentReturn = StockEntry::query()
            ->from('tabStock Entry as ste')
            ->join('tabStock Entry Detail as sted', 'ste.name', 'sted.parent')
            ->where('ste.docstatus', DocStatus::DRAFT)
            ->where('ste.purpose', StockEntryConstants::PURPOSE_MATERIAL_TRANSFER)
            ->where('ste.transfer_as', StockEntryConstants::TRANSFER_AS_FOR_RETURN)
            ->whereIn('sted.t_warehouse', $allowedWarehouses)
            ->where('ste.naming_series', StockEntryConstants::NAMING_SERIES_STEC)
            ->select('sted.name as stedname', 'ste.name', 'sted.t_warehouse', 'sted.s_warehouse', 'sted.item_code', 'sted.description', 'sted.transfer_qty', 'ste.sales_order_no', 'sted.status', 'ste.so_customer_name', 'sted.owner', 'ste.creation', 'sted.consignment_received_by', 'sted.consignment_date_received')
            ->orderBy('ste.creation', 'desc')
            ->orderByRaw("FIELD(sted.status, 'For Checking', 'For Return', 'Returned') ASC")
            ->get();

        $warehouseNames = collect($mrSalesReturn)
            ->pluck('t_warehouse')
            ->merge(collect($drSalesReturn)->pluck('warehouse'))
            ->merge(collect($consignmentReturn)->pluck('t_warehouse'))
            ->unique()
            ->filter()
            ->values()
            ->toArray();

        $parentWarehouses = $this->getWarehouseParentsBulk($warehouseNames);

        $list = [];
        foreach ($mrSalesReturn as $d) {
            $owner = ucwords(str_replace('.', ' ', explode('@', $d->owner)[0]));

            $list[] = [
                'c_name' => $d->stedname,
                'owner' => $owner,
                'name' => $d->name,
                'creation' => Carbon::parse($d->creation)->format('M-d-Y h:i A'),
                't_warehouse' => $d->t_warehouse,
                'item_code' => $d->item_code,
                'description' => $d->description,
                'transfer_qty' => number_format($d->transfer_qty),
                'sales_order_no' => $d->sales_order_no,
                'status' => $d->status,
                'so_customer_name' => $d->so_customer_name,
                'parent_warehouse' => Arr::get($parentWarehouses, $d->t_warehouse, null),
                'reference_doc' => 'stock_entry',
                'transaction_date' => $d->creation,
            ];
        }

        foreach ($drSalesReturn as $d) {
            $owner = ucwords(str_replace('.', ' ', explode('@', $d->owner)[0]));

            $list[] = [
                'c_name' => $d->c_name,
                'owner' => $owner,
                'name' => $d->name,
                'creation' => Carbon::parse($d->creation)->format('M-d-Y h:i A'),
                't_warehouse' => $d->warehouse,
                'item_code' => $d->item_code,
                'description' => $d->description,
                'transfer_qty' => number_format(abs($d->qty)),
                'sales_order_no' => $d->reference,
                'status' => $d->item_status,
                'so_customer_name' => $d->customer,
                'parent_warehouse' => Arr::get($parentWarehouses, $d->warehouse, null),
                'reference_doc' => 'delivery_note',
                'transaction_date' => $d->creation,
            ];
        }

        foreach ($consignmentReturn as $d) {
            $owner = ucwords(str_replace('.', ' ', explode('@', $d->owner)[0]));

            $list[] = [
                'c_name' => $d->stedname,
                'owner' => $owner,
                'name' => $d->name,
                'creation' => Carbon::parse($d->creation)->format('M-d-Y h:i A'),
                't_warehouse' => $d->t_warehouse,
                'item_code' => $d->item_code,
                'description' => $d->description,
                'transfer_qty' => number_format($d->transfer_qty),
                'sales_order_no' => $d->sales_order_no,
                'status' => $d->status,
                'so_customer_name' => $d->s_warehouse,
                'parent_warehouse' => Arr::get($parentWarehouses, $d->t_warehouse, null),
                'reference_doc' => 'stock_entry',
                'transaction_date' => $d->creation,
            ];
        }

        $list = collect($list)->sortByDesc('transaction_date')->values()->all();

        return response()->json(['mr_return' => $list]);
    }

    public function feedbackDetails($id)
    {
        // $user = Auth::user()->frappe_userid;
        // $allowedWarehouses = $this->userAllowedWarehouse($user);
        $try = DB::connection('mysql_mes')
            ->table('production_order AS po')
            ->where('po.production_order', $id)
            ->get();

        if (count($try) == 1) {
            $data = DB::connection('mysql_mes')
                ->table('production_order AS po')
                ->where('po.production_order', $id)
                ->select('po.*')
                ->first();

            $img = ItemImages::where('parent', $data->item_code)->orderBy('idx', 'asc')->value('image_path');
            $img = $img ? "/img/$img" : '/icon/no-img.png';
            $img = $this->base64Image($img);

            $q = [
                'production_order' => $data->production_order,
                'fg_warehouse' => $data->fg_warehouse,
                'src_warehouse' => $data->wip_warehouse,
                'sales_order' => $data->sales_order,
                'status' => $data->status,
                'material_request' => $data->material_request,
                'img' => $img,
                'customer' => $data->customer,
                'item_code' => $data->item_code,
                'description' => $data->description,
                'qty_to_receive' => $data->produced_qty - $data->feedback_qty,
                'feedback_qty' => $data->feedback_qty,
                'stock_uom' => $data->stock_uom,
            ];
        } else {
            $se = StockEntry::query()
                ->from('tabStock Entry as se')
                ->join('tabStock Entry Detail as sed', 'se.name', 'sed.parent')
                ->where('se.work_order', $id)
                ->first();

            $q[] = [
                'production_order' => $se->work_order,
                'fg_warehouse' => $se->to_warehouse,
                'sales_order_no' => $se->sales_order_no,
                'status' => $se->item_status,
                'material_request' => $se->material_request,
                'customer' => $se->customer,
                'item_code' => $se->item_code,
                'description' => $se->description,
                'qty_to_receive' => $se->actual_qty,
                'feedback_qty' => $se->transfer_qty,
                'stock_uom' => $se->stock_uom,
            ];
        }

        // return $q;
        return view('feedback_details_modal', compact('q'));
    }

    public function feedbackSubmit(Request $request)
    {
        DB::beginTransaction();
        try {
            $now = now();

            $erpUpdate = [];

            $erpUpdate = [
                'produced_qty' => $request->r_qty + $request->ofeedback_qty,
                'modified' => $now->toDateTimeString(),
                'modified_by' => Auth::user()->wh_user,
                'status' => $request->r_qty == $request->f_qty ? 'Completed' : 'In Process',
            ];

            $erpProd = WorkOrder::where('name', $request->prod_order)->where('docstatus', 1)->update($erpUpdate);

            $mesUpdate = [];

            $mesUpdate = [
                'feedback_qty' => $request->r_qty + $request->ofeedback_qty,
                'last_modified_by' => Auth::user()->wh_user,
                'last_modified_at' => $now->toDateTimeString(),
            ];

            // return $mesUpdate;
            $mesProd = DB::connection('mysql_mes')->table('production_order as po')->where('po.production_order', $request->prod_order)->update($mesUpdate);

            $feedbackLog = [];

            $feedbackLog = [
                'production_order' => $request->prod_order,
                'ste_no' => '',
                'item_code' => $request->itemCode,
                'item_name' => $request->itemDesc,
                'feedbacked_qty' => $request->r_qty,
                'from_warehouse' => $request->src_wh,
                'to_warehouse' => $request->to_wh,
                'transaction_date' => $now->format('Y-m-d'),
                'transaction_time' => $now->format('H:i:s'),
                'status' => '',
                'created_at' => $now->toDateTimeString(),
                'created_by' => Auth::user()->wh_user,
            ];

            // return $feedbackLog;

            $mesLog = DB::connection('mysql_mes')->table('feedbacked_logs')->insert($feedbackLog);

            DB::commit();

            return redirect()->back();
        } catch (Exception $e) {
            DB::rollback();
        }
    }

    public function getPsDetails(Request $request, $id)
    {
        if ($request->type == 'packed_item') {
            $q = PackingSlip::query()
                ->from('tabPacking Slip as ps')
                ->join('tabPacking Slip Item as psi', 'ps.name', 'psi.parent')
                ->join('tabPacked Item as pi', 'pi.name', 'psi.pi_detail')
                ->join('tabDelivery Note Item as dri', 'dri.parent', 'ps.delivery_note')
                ->join('tabDelivery Note as dr', 'dri.parent', 'dr.name')
                ->whereRaw(('dri.item_code = pi.parent_item'))
                ->where('ps.docstatus', '<', 2)
                ->whereIn('ps.item_status', ['For Checking', 'Issued'])
                ->where('psi.name', $id)
                ->whereIn('dri.docstatus', [0, 1])
                ->select('psi.barcode', 'psi.status', 'ps.name', 'ps.delivery_note', 'dri.item_code', 'psi.description', 'psi.qty', 'psi.name as id', 'dri.warehouse', 'psi.status', 'dri.stock_uom', 'psi.qty', 'dri.name as dri_name', 'dr.reference as sales_order', 'dri.uom', 'ps.docstatus')
                ->first();
        } else {
            // Use leftJoin for dri/dr so we find the row even when no Delivery Note Item exists (matches list query).
            $q = PackingSlip::query()
                ->from('tabPacking Slip as ps')
                ->join('tabPacking Slip Item as psi', 'ps.name', 'psi.parent')
                ->leftJoin('tabDelivery Note Item as dri', function ($join) {
                    $join->on('dri.parent', '=', 'ps.delivery_note')
                        ->on('dri.item_code', '=', 'psi.item_code');
                })
                ->leftJoin('tabDelivery Note as dr', 'dri.parent', '=', 'dr.name')
                ->where('ps.docstatus', '<', 2)
                ->where('psi.name', $id)
                ->select(
                    'psi.barcode',
                    'psi.status',
                    'ps.name',
                    'ps.delivery_note',
                    'psi.item_code',
                    'psi.description',
                    'psi.qty',
                    'psi.name as id',
                    DB::raw('COALESCE(dri.warehouse, "") as warehouse'),
                    'psi.status',
                    DB::raw('COALESCE(dri.stock_uom, psi.stock_uom) as stock_uom'),
                    DB::raw('COALESCE(dri.uom, psi.stock_uom) as uom'),
                    'dri.name as dri_name',
                    DB::raw('COALESCE(dr.reference, ps.sales_order) as sales_order'),
                    'ps.docstatus'
                )
                ->first();

            // Fallback 1: find by packing slip item only (no Delivery Note)
            if (! $q) {
                $q = PackingSlip::query()
                    ->from('tabPacking Slip as ps')
                    ->join('tabPacking Slip Item as psi', 'ps.name', 'psi.parent')
                    ->where('ps.docstatus', '<', 2)
                    ->where('psi.name', $id)
                    ->select(
                        'psi.barcode',
                        'psi.status',
                        'ps.name',
                        'ps.delivery_note',
                        'psi.item_code',
                        'psi.description',
                        'psi.qty',
                        'psi.name as id',
                        DB::raw('"" as warehouse'),
                        'psi.status as status',
                        'psi.stock_uom',
                        'psi.stock_uom as uom',
                        DB::raw('NULL as dri_name'),
                        'ps.sales_order as sales_order',
                        'ps.docstatus'
                    )
                    ->first();
            }

            // Fallback 2: treat id as packing slip name (ps.name) and use first item (list may show ps.name in UI)
            if (! $q) {
                $q = PackingSlip::query()
                    ->from('tabPacking Slip as ps')
                    ->join('tabPacking Slip Item as psi', 'ps.name', 'psi.parent')
                    ->where('ps.docstatus', '<', 2)
                    ->where('ps.name', $id)
                    ->select(
                        'psi.barcode',
                        'psi.status',
                        'ps.name',
                        'ps.delivery_note',
                        'psi.item_code',
                        'psi.description',
                        'psi.qty',
                        'psi.name as id',
                        DB::raw('"" as warehouse'),
                        'psi.status as status',
                        'psi.stock_uom',
                        'psi.stock_uom as uom',
                        DB::raw('NULL as dri_name'),
                        'ps.sales_order as sales_order',
                        'ps.docstatus'
                    )
                    ->orderBy('psi.idx')
                    ->first();
            }
        }

        if (! $q) {
            Log::warning('getPsDetails: item not found', ['id' => $id, 'type' => $request->type]);
            return ApiResponse::modal(false, 'Not Found', 'Item not found. Please reload the page.', 422);
        }

        $warehouse = trim((string) ($q->warehouse ?? ''));
        if (! $this->canAccessWarehouse($warehouse)) {
            return ApiResponse::modal(
                false,
                'Access Denied',
                'You do not have access to warehouse <b>'.e($warehouse !== '' ? $warehouse : '(none)').'</b>.',
                403
            );
        }

        $itemDetails = Item::query()->where('name', $q->item_code)->first();

        $img = ItemImages::query()->where('parent', $q->item_code)->orderBy('idx', 'asc')->pluck('image_path')->first();
        $img = $img ? "/img/$img" : '/icon/no-img.png';
        $img = $this->base64Image($img);

        $isBundle = false;
        if (! $itemDetails->is_stock_item) {
            $isBundle = ProductBundle::query()->where('name', $q->item_code)->exists();
        }
        $stockReservationDetails = [];
        $productBundleItems = [];
        $soDetails = SalesOrder::query()->where('name', $q->sales_order)->first();

        if ($isBundle) {
            $query = PackedItem::query()->where('parent_detail_docname', $q->dri_name)->get();

            $itemWarehousePairs = $query->map(fn ($row) => [$row->item_code, $row->warehouse])->unique()->values()->toArray();
            $availableQtyMap = $this->getAvailableQtyBulk($itemWarehousePairs);

            $reservationPairsForBulk = $query->map(fn ($row) => [$row->item_code, $q->warehouse])->unique()->values()->toArray();
            $stockReservationByKey = $soDetails
                ? $this->getStockReservationBulk($reservationPairsForBulk, $soDetails->sales_person, $soDetails->project, null, $soDetails->order_type, $soDetails->po_no)
                : [];

            foreach ($query as $row) {
                $availableQtyRow = $availableQtyMap["{$row->item_code}-{$row->warehouse}"] ?? 0;

                $productBundleItems[] = [
                    'item_code' => $row->item_code,
                    'description' => $row->description,
                    'uom' => $row->uom,
                    'qty' => ($row->qty * 1),
                    'available_qty' => $availableQtyRow,
                    'warehouse' => $row->warehouse,
                ];

                $stockReservationDetails = $stockReservationByKey["{$row->item_code}-{$q->warehouse}"] ?? null;
            }
        }

        if (! $stockReservationDetails && $soDetails) {
            $stockReservationDetails = $this->getStockReservation($q->item_code, $q->warehouse, $soDetails->sales_person, $soDetails->project, null, $soDetails->order_type, $soDetails->po_no);
        }
        if (! $stockReservationDetails) {
            $stockReservationDetails = [];
        }

        $availableQty = $this->getAvailableQty($q->item_code, $q->warehouse);

        $uomConversion = [];
        if ($q->uom != $q->stock_uom) {
            $uomConversion = UOMConversionDetail::query()
                ->where('parent', $q->item_code)
                ->whereIn('uom', [$q->uom, $q->stock_uom])
                ->orderBy('idx', 'asc')
                ->get();
        }

        $data = [
            'id' => $q->id,
            'type' => $request->type,
            'barcode' => $q->barcode,
            'item_image' => $img,  // $itemDetails->item_image_path,
            'delivery_note' => $q->delivery_note,
            'description' => $q->description,
            'item_code' => $q->item_code,
            'name' => $q->name,
            'sales_order' => $q->sales_order,
            'status' => $q->status,
            'stock_uom' => $q->stock_uom,
            'uom' => $q->uom,
            'qty' => ($q->qty * 1),
            'warehouse' => $q->warehouse,
            'available_qty' => $availableQty,
            'is_bundle' => $isBundle,
            'product_bundle_items' => $productBundleItems,
            'dri_name' => $q->dri_name,
            'stock_reservation' => $stockReservationDetails,
            'uom_conversion' => $uomConversion,
            'reference' => 'Picking Slip',
            'docstatus' => $q->docstatus,
        ];

        $isStockEntry = false;

        return view('deliveries_modal_content', compact('data', 'isStockEntry'));
    }

    public function submitSalesReturn(Request $request)
    {
        try {
            $childId = $request->child_tbl_id;
            $stockEntry = StockEntry::with('items')->whereHas('items', function ($item) use ($childId) {
                return $item->where('name', $childId);
            })->first();

            $now = now();

            if (! $stockEntry) {
                throw new Exception('Record not found');
            }

            $stockEntry->qty = (float) $stockEntry->qty;

            $stockEntryItem = collect($stockEntry->items)->where('name', $childId)->first();
            $itemCode = $stockEntryItem->item_code;
            $itemDetails = Item::find($itemCode);

            if (in_array($stockEntry->item_status, [StockEntryConstants::STATUS_ISSUED, StockEntryConstants::STATUS_RETURNED])) {
                throw new Exception("Item already $stockEntry->item_status");
            }

            if ($stockEntry->docstatus == DocStatus::SUBMITTED) {
                throw new Exception('Item already issued.');
            }

            if (! $itemDetails) {
                throw new Exception("Item <b>$itemCode</b> not found.");
            }

            if ($itemDetails->is_stock_item == 0) {
                throw new Exception("Item <b>$itemCode</b> is not a stock item.");
            }

            if ($request->barcode != $itemCode) {
                throw new Exception("Invalid barcode for <b>$itemCode</b>.");
            }

            if ($request->qty <= 0) {
                throw new Exception('Qty cannot be less than or equal to 0.');
            }

            foreach ($stockEntry->items as $item) {  // Update only the specific child
                if ($item->name === $childId) {
                    $item->session_user = Auth::user()->wh_user;
                    $item->status = StockEntryConstants::STATUS_RETURNED;
                    $item->transfer_qty = $request->qty;
                    $item->qty = $request->qty;
                    $item->issued_qty = $request->qty;
                    $item->validate_item_code = $request->barcode;
                    $item->date_modified = $now->toDateTimeString();
                    break;
                }
            }

            $pendingItems = collect($stockEntry->items)->where('name', $childId)->where('status', StockEntryConstants::STATUS_FOR_CHECKING)->count();
            if ($pendingItems <= 0) {
                $stockEntry->item_status = StockEntryConstants::STATUS_RETURNED;
            }

            $response = $this->erpPut('Stock Entry', $stockEntry->name, collect($stockEntry)->toArray());
            if (! Arr::has($response, 'data')) {
                if (Arr::has($response, 'exc_type') && $response['exc_type'] == 'TimestampMismatchError') {
                    $stockEntryData = $this->erpGet('Stock Entry', $stockEntry->name);
                    $stockEntryData = $stockEntryData['data'] ?? null;
                    if ($stockEntryData) {
                        $stockEntryData['items'] = collect($stockEntryData['items'])->map(function ($item) use ($request, $now, $childId) {
                            $item['qty'] = (float) ($item['qty'] ?? 0);
                            if (($item['name'] ?? '') === $childId) {
                                $item['session_user'] = Auth::user()->wh_user;
                                $item['status'] = StockEntryConstants::STATUS_RETURNED;
                                $item['transfer_qty'] = $request->qty;
                                $item['qty'] = (float) $request->qty;
                                $item['issued_qty'] = $request->qty;
                                $item['validate_item_code'] = $request->barcode;
                                $item['date_modified'] = $now->toDateTimeString();
                            }

                            return $item;
                        })->toArray();
                        $pendingItems = collect($stockEntryData['items'])->where('name', '!=', $childId)->where('status', StockEntryConstants::STATUS_FOR_CHECKING)->count();
                        if ($pendingItems <= 0) {
                            $stockEntryData['item_status'] = StockEntryConstants::STATUS_RETURNED;
                        }
                        $response = $this->erpPut('Stock Entry', $stockEntryData['name'], $stockEntryData);
                    }
                }
                if (! Arr::has($response, 'data')) {
                    $err = data_get($response, 'exception', 'An error occured while updating Stock Entry');
                    throw new Exception($err);
                }
            }

            return ApiResponse::success("Item <b>$itemCode</b> has been returned");
        } catch (Exception $e) {
            Log::error('MainController returnItem failed', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return ApiResponse::failure($e->getMessage());
        }
    }

    public function update_pending_ste_item_status()
    {
        return $this->pendingStePsStatusService->updatePendingSteItemStatus();
    }

    public function update_pending_ps_item_status($id)
    {
        return $this->pendingStePsStatusService->updatePendingPsItemStatus(
            (string) $id,
            fn (string $doctype, string $name, array $data) => $this->erpPut($doctype, $name, $data)
        );
    }

    public function getAthenaTransactions(Request $request, $itemCode)
    {
        $userGroup = Auth::user()->user_group;

        $normalizeFilter = function ($value, $maxLength = 255) {
            if ($value === null || ! is_scalar($value)) {
                return null;
            }
            $value = trim(str_replace('null', '', (string) $value));
            if ($value === '' || strlen($value) > $maxLength) {
                return null;
            }
            return $value;
        };

        $reqWhUser = $normalizeFilter($request->input('wh_user'));
        $reqSrcWh = $normalizeFilter($request->input('src_wh'));
        $reqTrgWh = $normalizeFilter($request->input('trg_wh'));
        $reqWarehouse = $normalizeFilter($request->input('warehouse')) ?? $normalizeFilter($request->input('warehouse_id'));
        $reqAthDates = $normalizeFilter($request->input('ath_dates'), 100);

        $dateFrom = null;
        $dateTo = null;
        if ($reqAthDates !== null && str_contains($reqAthDates, ' to ')) {
            $dates = explode(' to ', $reqAthDates, 2);
            $dateFrom = Carbon::parse(trim($dates[0]));
            $dateTo = isset($dates[1]) ? Carbon::parse(trim($dates[1]))->endOfDay() : $dateFrom->copy()->endOfDay();
        }

        $query = AthenaTransaction::query()
            ->where('item_code', $itemCode)
            ->where(function ($q) {
                $q->where('status', 'Issued')->orWhereNull('status');
            })
            ->when($reqWhUser !== null, function ($query) use ($reqWhUser) {
                return $query->where('warehouse_user', $reqWhUser);
            })
            ->when($reqSrcWh !== null, function ($query) use ($reqSrcWh) {
                return $query->where('source_warehouse', $reqSrcWh);
            })
            ->when($reqTrgWh !== null, function ($query) use ($reqTrgWh) {
                return $query->where('target_warehouse', $reqTrgWh);
            })
            ->when($reqWarehouse !== null, function ($query) use ($reqWarehouse) {
                return $query->where(function ($q) use ($reqWarehouse) {
                    $q->where('source_warehouse', $reqWarehouse)
                        ->orWhere('target_warehouse', $reqWarehouse);
                });
            })
            ->when($dateFrom !== null && $dateTo !== null, function ($query) use ($dateFrom, $dateTo) {
                return $query->whereBetween('transaction_date', [$dateFrom, $dateTo]);
            })
            ->orderByRaw('creation IS NULL, creation desc')   // latest-created row first; NULLs last
            ->orderByRaw('transaction_date IS NULL, transaction_date desc')
            ->orderBy('name', 'desc');

        if (config('app.debug')) {
            Log::debug('Athena transactions query', [
                'sql' => $query->toSql(),
                'bindings' => $query->getBindings(),
                'filters' => [
                    'src_wh' => $reqSrcWh,
                    'trg_wh' => $reqTrgWh,
                    'warehouse' => $reqWarehouse,
                    'wh_user' => $reqWhUser,
                    'date_from' => $dateFrom?->toIso8601String(),
                    'date_to' => $dateTo?->toIso8601String(),
                ],
            ]);
        }

        $logs = $query->paginate(15)->withQueryString();

        $productionLogs = collect($logs->items())->groupBy('purpose');
        $productionLogs = Arr::get($productionLogs, 'Material Transfer for Manufacture', []);

        $productionOrders = StockEntry::query()->whereIn('name', collect($productionLogs)->pluck('reference_parent'))->pluck('work_order', 'name');

        $steNames = array_column($logs->items(), 'reference_parent');

        $steRemarks = StockEntry::query()
            ->whereIn('name', $steNames)
            ->select('purpose', 'transfer_as', 'receive_as', 'issue_as', 'name')
            ->get();

        $steRemarks = collect($steRemarks)->groupBy('name')->toArray();

        // Batch load reference docs by type to avoid N+1 (whitelist to prevent table-name injection)
        $psRef = ['Packing Slip', 'Picking Slip'];
        $allowedReferenceTypes = ['Packing Slip', 'Sales Order', 'Stock Entry', 'Delivery Note', 'Material Request', 'Purchase Order', 'Work Order'];
        $refsByType = [];
        foreach ($logs as $row) {
            $referenceType = (in_array($row->reference_type, $psRef)) ? 'Packing Slip' : $row->reference_type;
            if (! in_array($referenceType, $allowedReferenceTypes, true)) {
                continue;
            }
            $refsByType[$referenceType] = ($refsByType[$referenceType] ?? []) + [$row->reference_parent => true];
        }
        $referencesByType = [];
        foreach ($refsByType as $referenceType => $ids) {
            $ids = array_keys($ids);
            $referencesByType[$referenceType] = DB::table('tab'.$referenceType)
                ->whereIn('name', $ids)
                ->get()
                ->keyBy('name');
        }

        // Batch-load session_user from child rows (Packing Slip Item, Stock Entry Detail, Delivery Note Item) for "Issued By" fallback when warehouse_user is empty
        $childTableByRefType = [
            'Packing Slip' => 'tabPacking Slip Item',
            'Stock Entry' => 'tabStock Entry Detail',
            'Delivery Note' => 'tabDelivery Note Item',
        ];
        $pairsByRefType = [];
        foreach ($logs as $row) {
            $refType = in_array($row->reference_type, $psRef) ? 'Packing Slip' : $row->reference_type;
            if (! isset($childTableByRefType[$refType])) {
                continue;
            }
            $pairsByRefType[$refType][$row->reference_parent.'|'.$row->reference_name] = [$row->reference_parent, $row->reference_name];
        }
        $childSessionUserMap = [];
        foreach ($pairsByRefType as $refType => $pairs) {
            $table = $childTableByRefType[$refType];
            $uniquePairs = collect($pairs)->unique(fn ($p) => $p[0].'|'.$p[1])->values()->all();
            if (empty($uniquePairs)) {
                continue;
            }
            $query = DB::table($table)->select('parent', 'name', 'session_user');
            $query->where(function ($q) use ($uniquePairs) {
                foreach ($uniquePairs as [$parent, $name]) {
                    $q->orWhere(function ($q2) use ($parent, $name) {
                        $q2->where('parent', $parent)->where('name', $name);
                    });
                }
            });
            foreach ($query->get() as $r) {
                $sessionUser = trim((string) ($r->session_user ?? ''));
                if ($sessionUser !== '') {
                    $childSessionUserMap[$r->parent.'|'.$r->name] = $sessionUser;
                }
            }
        }

        $list = [];
        foreach ($logs as $row) {
            $referenceType = (in_array($row->reference_type, $psRef)) ? 'Packing Slip' : $row->reference_type;

            $existingReferenceNo = data_get($referencesByType, "{$referenceType}.{$row->reference_parent}");
            if (! $existingReferenceNo) {
                $status = 'DELETED';
            } else {
                if ($existingReferenceNo->docstatus == 2 or $row->docstatus == 2) {
                    $status = 'CANCELLED';
                } elseif ($existingReferenceNo->docstatus == 0) {
                    $status = 'DRAFT';
                } else {
                    $status = 'SUBMITTED';
                }
            }

            $remarks = Arr::get($steRemarks, $row->reference_parent, []);
            if (count($remarks) > 0) {
                $firstRemark = $remarks[0];
                $purpose = data_get($firstRemark, 'purpose');
                if ($purpose == 'Material Issue') {
                    $remarks = data_get($firstRemark, 'issue_as');
                } elseif ($purpose == 'Material Transfer') {
                    $remarks = data_get($firstRemark, 'transfer_as');
                } elseif ($purpose == 'Material Receipt') {
                    $remarks = data_get($firstRemark, 'receive_as');
                } elseif ($purpose == 'Material Transfer for Manufacture') {
                    $remarks = 'Materials Withdrawal';
                } else {
                    $remarks = '-';
                }
            } else {
                $remarks = null;
            }

            $requestedBy = trim((string) (data_get($existingReferenceNo, 'owner') ?? ''));
            $requestedBy = $requestedBy !== '' ? $requestedBy : AthenaTransaction::EMPTY_USER_PLACEHOLDER;

            // Issued By: Athena Transaction warehouse_user (session at insert), or fallback to reference child row session_user (e.g. Packing Slip Item)
            $issuedBy = trim((string) ($row->warehouse_user ?? ''));
            if ($issuedBy === '') {
                $childKey = $row->reference_parent.'|'.$row->reference_name;
                $issuedBy = $childSessionUserMap[$childKey] ?? '';
            }
            $issuedBy = $issuedBy !== '' ? $issuedBy : AthenaTransaction::EMPTY_USER_PLACEHOLDER;

            $requestedAt = data_get($existingReferenceNo, 'creation');
            $issuedAt = $row->transaction_date;

            $list[] = [
                'reference_name' => $row->reference_name,
                'item_code' => $row->item_code,
                'reference_parent' => $row->reference_parent,
                'source_warehouse' => $row->source_warehouse,
                'target_warehouse' => $row->target_warehouse,
                'reference_type' => $row->purpose,
                'issued_qty' => $row->issued_qty * 1,
                'reference_no' => $row->reference_no,
                'production_order' => Arr::get($productionOrders, $row->reference_parent),
                'requested_by' => $requestedBy,
                'requested_at' => $requestedAt,
                'issued_by' => $issuedBy,
                'issued_at' => $issuedAt,
                'status' => $status,
                'remarks' => $remarks,
            ];
        }

        $issuedSteNames = DB::table('tabAthena Transactions')
            ->where('item_code', $itemCode)
            ->where(function ($q) {
                $q->where('status', 'Issued')->orWhereNull('status');
            })
            ->pluck('reference_parent')
            ->unique()
            ->values()
            ->all();
        if ($logs->currentPage() === 1) {
            $draftSteRows = DB::table('tabStock Entry as ste')
                ->join('tabStock Entry Detail as sted', 'ste.name', 'sted.parent')
                ->where('ste.docstatus', 0)
                ->where('sted.item_code', $itemCode)
                ->whereNotIn('ste.name', $issuedSteNames ?: [''])
                ->select('ste.name as ste_name', 'ste.creation', 'ste.owner', 'ste.modified_by', 'ste.purpose', 'ste.transfer_as', 'sted.s_warehouse', 'sted.t_warehouse', 'sted.qty', 'sted.name as reference_name', 'sted.transfer_qty')
                ->orderByRaw('ste.creation desc')
                ->limit(30)
                ->get();
            $draftBySte = $draftSteRows->groupBy('ste_name');
            $draftList = [];
            foreach ($draftBySte as $steName => $rows) {
                $first = $rows->first();
                $totalQty = $rows->sum(fn ($r) => (float) ($r->transfer_qty ?? $r->qty ?? 0));
                $transferAs = $first->transfer_as ?? null;
                $remarks = $first->purpose === 'Material Transfer' ? $transferAs : null;
                $draftList[] = [
                    'reference_name' => $first->reference_name,
                    'item_code' => $itemCode,
                    'reference_parent' => $steName,
                    'source_warehouse' => $first->s_warehouse,
                    'target_warehouse' => $first->t_warehouse,
                    'reference_type' => $first->purpose ?? 'Stock Entry',
                    'issued_qty' => $totalQty,
                    'reference_no' => null,
                    'production_order' => null,
                    'requested_by' => trim((string) ($first->owner ?? '')) ?: AthenaTransaction::EMPTY_USER_PLACEHOLDER,
                    'requested_at' => $first->creation,
                    'issued_by' => AthenaTransaction::EMPTY_USER_PLACEHOLDER,
                    'issued_at' => null,
                    'status' => 'DRAFT',
                    'remarks' => $remarks,
                ];
            }
            $list = array_merge($draftList, $list);
        }

        $emptyUserPlaceholder = AthenaTransaction::EMPTY_USER_PLACEHOLDER;

        return view('tbl_athena_transactions', compact('list', 'logs', 'itemCode', 'userGroup', 'emptyUserPlaceholder'));
    }

    public function cancelIssuedItem(Request $request)
    {
        DB::beginTransaction();
        try {
            $now = now();
            switch ($request->reference) {
                case 'Stock Entry':
                    $q = StockEntryDetail::query()
                        ->from('tabStock Entry Detail as sted')
                        ->join('tabStock Entry as ste', 'ste.name', 'sted.parent')
                        ->where('sted.name', $request->name)
                        ->first();

                    if (! $q) {
                        return ApiResponse::failureLegacy('Stock Entry not found.');
                    }

                    if ($q->status == 'For Checking') {
                        return ApiResponse::failureLegacy('Item already cancelled.');
                    }

                    StockEntryDetail::query()->where('name', $request->name)->update([
                        'status' => 'For Checking',
                        'modified_by' => Auth::user()->wh_user,
                        'modified' => $now->toDateTimeString(),
                    ]);

                    if ($q->item_status == 'Issued') {
                        StockEntry::query()->where('name', $q->name)->update([
                            'item_status' => 'For Checking',
                            'modified' => $now->toDateTimeString(),
                            'modified_by' => Auth::user()->wh_user,
                        ]);
                    }
                    break;
                case 'Delivery Note':
                    $q = DeliveryNote::query()
                        ->from('tabDelivery Note as dr')
                        ->join('tabDelivery Note Item as dri', 'dri.parent', 'dr.name')
                        ->where('dr.is_return', 1)
                        ->where('dr.docstatus', 0)
                        ->where('dri.name', $request->name)
                        ->select('dri.barcode_return', 'dri.name as c_name', 'dr.name', 'dr.customer', 'dri.item_code', 'dri.description', 'dri.warehouse', 'dri.qty', 'dri.against_sales_order', 'dr.dr_ref_no', 'dri.item_status', 'dri.stock_uom', 'dr.owner', 'dr.docstatus', 'dri.barcode', 'dri.parent', 'dri.session_user', 'dri.item_status')
                        ->first();

                    if (! $q) {
                        return ApiResponse::failureLegacy('Delivery Receipt not found.');
                    }

                    if ($q->item_status == 'For Return') {
                        return ApiResponse::failureLegacy('Item already cancelled.');
                    }

                    DeliveryNoteItem::query()->where('name', $request->name)->update([
                        'item_status' => 'For Return',
                        'modified_by' => Auth::user()->wh_user,
                        'modified' => $now->toDateTimeString(),
                    ]);
                    break;
                default:
                    $q = PackingSlip::query()
                        ->from('tabPacking Slip as ps')
                        ->join('tabPacking Slip Item as psi', 'ps.name', 'psi.parent')
                        ->join('tabDelivery Note Item as dri', 'dri.parent', 'ps.delivery_note')
                        ->join('tabDelivery Note as dr', 'dri.parent', 'dr.name')
                        ->whereRaw(('dri.item_code = psi.item_code'))
                        ->where('psi.name', $request->name)
                        ->select('psi.name', 'psi.parent', 'psi.item_code', 'psi.description', 'ps.delivery_note', 'dri.warehouse', 'psi.qty', 'psi.barcode', 'psi.session_user', 'psi.stock_uom', 'psi.parent')
                        ->first();

                    if (! $q) {
                        return ApiResponse::failureLegacy('Delivery Receipt not found.');
                    }

                    if ($q->status == 'For Checking') {
                        return ApiResponse::failureLegacy('Item already cancelled.');
                    }

                    PackingSlipItem::query()->where('name', $request->name)->update([
                        'status' => 'For Checking',
                        'modified' => $now->toDateTimeString(),
                        'modified_by' => Auth::user()->wh_user,
                    ]);

                    if ($q->item_status == 'Issued') {
                        PackingSlip::query()->where('name', $q->parent)->update([
                            'item_status' => 'For Checking',
                            'modified' => $now->toDateTimeString(),
                            'modified_by' => Auth::user()->wh_user,
                        ]);
                    }
                    break;
            }

            AthenaTransaction::query()->where('reference_name', $request->name)->update([
                'modified' => $now->toDateTimeString(),
                'modified_by' => Auth::user()->wh_user,
                'status' => 'Cancelled',
            ]);

            DB::commit();

            return ApiResponse::successLegacy('Issued item(s) cancelled.');
        } catch (\Throwable $th) {
            Log::error('MainController cancelIssuedItem failed', [
                'message' => $th->getMessage(),
                'trace' => $th->getTraceAsString(),
            ]);
            DB::rollback();

            return ApiResponse::failureLegacy('An error occured. Please try again.');
        }
    }

    public function cancelAthenaTransaction(Request $request)
    {
        DB::beginTransaction();
        try {
            $aTstatusUpdate = [
                'docstatus' => 2,
            ];

            $sEstatusUpdate = [
                'item_status' => 'For Checking',
            ];

            $sEDstatusUpdate = [
                'status' => 'For Checking',
                'session_user' => '',
                'issued_qty' => 0,
                'date_modified' => null,
            ];

            $pSIstatusUpdate = [
                'status' => 'For Checking',
                'session_user' => '',
                'barcode' => '',
                'date_modified' => null,
            ];

            $ATcancel = AthenaTransaction::query()->where('reference_parent', $request->athena_transaction_number)->update($aTstatusUpdate);
            $SEcancel = StockEntry::query()->where('name', $request->athena_transaction_number)->update($sEstatusUpdate);
            $SEDcancel = StockEntryDetail::query()->where('parent', $request->athena_transaction_number)->update($sEDstatusUpdate);
            $pSstatusUpdate = PackingSlip::query()->where('name', $request->athena_transaction_number)->update($sEstatusUpdate);
            $pSIstatusUpdate = PackingSlipItem::query()->where('name', $request->athena_reference_name)->update($pSIstatusUpdate);

            DB::commit();

            return ApiResponse::success('<b>'.$request->athena_transaction_number.'</b> has been cancelled.', ['item_code' => $request->itemCode]);
        } catch (Exception $e) {
            Log::error('MainController cancelAthenaTransaction failed', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            DB::rollback();

            return ApiResponse::failure('Error creating transaction. Please contact your system administrator.');
        }
    }

    public function getStockLedger(Request $request, $itemCode)
    {
        $warehouseUser = [];
        if ($request->filled('wh_user') && $request->input('wh_user') !== 'null') {
            $whUserInput = $request->input('wh_user');
            $userQry = WarehouseUsers::query()
                ->where('full_name', 'LIKE', '%'.$whUserInput.'%')
                ->orWhere('wh_user', 'LIKE', '%'.$whUserInput.'%')
                ->first();
            $warehouseUser = $userQry ? [$userQry->wh_user, $userQry->full_name] : [$whUserInput];
        }

        // Join Stock Entry once for purpose / sales order (avoids repeated GROUP_CONCAT(purpose) per row).
        // Detail + packing-slip fields stay as correlated subqueries — pre-aggregated JOINs broke on some MySQL/MariaDB builds (ONLY_FULL_GROUP_BY / GROUP_CONCAT).
        $logs = StockLedgerEntry::query()
            ->from('tabStock Ledger Entry as sle')
            ->where('sle.item_code', $itemCode)
            ->where('sle.is_cancelled', 0)
            ->leftJoin('tabStock Entry as ste', 'ste.name', '=', 'sle.voucher_no')
            ->select(DB::raw('(SELECT GROUP_CONCAT(name) FROM `tabPacking Slip` where delivery_note = sle.voucher_no) as dr_voucher_no'))
            ->addSelect(DB::raw('
                (CASE
                    WHEN ste.purpose IN ("Material Transfer for Manufacture", "Material Transfer", "Material Issue") THEN (SELECT IFNULL(date_modified, modified) FROM `tabStock Entry Detail` where parent = sle.voucher_no and item_code = sle.item_code limit 1)
                    WHEN ste.purpose IN ("Manufacture") THEN ste.modified
                    WHEN sle.voucher_type in ("Picking Slip", "Packing Slip", "Delivery Note") THEN (SELECT IFNULL(psi.date_modified, psi.modified) FROM `tabPacking Slip` as ps join `tabPacking Slip Item` as psi on ps.name = psi.parent where ps.delivery_note = sle.voucher_no and item_code = sle.item_code limit 1)
                ELSE
                    sle.posting_date
                END) as ste_date_modified'))
            ->addSelect(DB::raw('
                (CASE
                    WHEN ste.purpose IN ("Material Transfer for Manufacture", "Material Transfer", "Material Issue") THEN (SELECT IFNULL(session_user, modified_by) FROM `tabStock Entry Detail` where parent = sle.voucher_no and item_code = sle.item_code limit 1)
                    WHEN sle.voucher_type in ("Picking Slip", "Packing Slip", "Delivery Note") THEN (SELECT IFNULL(psi.session_user, psi.modified_by) FROM `tabPacking Slip` as ps join `tabPacking Slip Item` as psi on ps.name = psi.parent where ps.delivery_note = sle.voucher_no and item_code = sle.item_code limit 1)
                ELSE
                    sle.modified_by
                END) as ste_session_user'))
            ->addSelect(DB::raw('ste.purpose as ste_purpose'))
            ->addSelect(DB::raw('ste.sales_order_no as ste_sales_order'))
            ->addSelect(DB::raw('(SELECT GROUP_CONCAT(DISTINCT purchase_order) FROM `tabPurchase Receipt Item` where parent = sle.voucher_no and item_code = sle.item_code) as pr_voucher_no'))
            ->addSelect('sle.voucher_type', 'sle.voucher_no', 'sle.warehouse', 'sle.actual_qty', 'sle.qty_after_transaction', 'sle.posting_date')
            ->when(! empty($warehouseUser), function ($query) use ($warehouseUser) {
                return $query->whereIn(DB::raw('
                    (CASE
                        WHEN ste.purpose IN ("Material Transfer for Manufacture", "Material Transfer", "Material Issue") THEN (SELECT IFNULL(session_user, modified_by) FROM `tabStock Entry Detail` where parent = sle.voucher_no and item_code = sle.item_code limit 1)
                        WHEN sle.voucher_type in ("Picking Slip", "Packing Slip", "Delivery Note") THEN (SELECT IFNULL(psi.session_user, psi.modified_by) FROM `tabPacking Slip` as ps join `tabPacking Slip Item` as psi on ps.name = psi.parent where ps.delivery_note = sle.voucher_no and item_code = sle.item_code limit 1)
                    ELSE
                        sle.modified_by
                    END)'), $warehouseUser);
            })
            ->when($request->filled('erp_wh') && $request->input('erp_wh') !== 'null', function ($query) use ($request) {
                return $query->where('sle.warehouse', $request->input('erp_wh'));
            })
            ->when($request->filled('erp_d') && $request->input('erp_d') !== 'null', function ($query) use ($request) {
                $dates = explode(' to ', $request->erp_d);

                return $query->whereBetween(DB::raw('
                    (CASE
                        WHEN ste.purpose IN ("Material Transfer for Manufacture", "Material Transfer", "Material Issue") THEN (SELECT IFNULL(date_modified, modified) FROM `tabStock Entry Detail` where parent = sle.voucher_no and item_code = sle.item_code limit 1)
                        WHEN ste.purpose IN ("Manufacture") THEN ste.modified
                        WHEN sle.voucher_type in ("Picking Slip", "Packing Slip", "Delivery Note") THEN (SELECT psi.date_modified FROM `tabPacking Slip` as ps join `tabPacking Slip Item` as psi on ps.name = psi.parent where ps.delivery_note = sle.voucher_no and item_code = sle.item_code limit 1)
                    ELSE
                        sle.posting_date
                    END)'), [Carbon::parse($dates[0]), Carbon::parse($dates[1])]);
            })
            ->orderBy('sle.posting_date', 'desc')
            ->orderBy('sle.posting_time', 'desc')
            ->orderBy('sle.name', 'desc')
            ->paginate(20)
            ->withQueryString();

        $pickingSlips = array_filter(collect($logs->items())->pluck('dr_voucher_no')->toArray());

        $overridedPs = DB::connection('mysql')
            ->table('tabPacking Slip Item')
            ->whereIn('parent', $pickingSlips)
            ->where('status', 'For Checking')
            ->distinct()
            ->pluck('parent')
            ->toArray();

        $list = [];
        foreach ($logs as $row) {
            if ($row->voucher_type == 'Delivery Note') {
                $voucherNo = $row->dr_voucher_no;
                $transaction = 'Picking Slip';
            } elseif ($row->voucher_type == 'Purchase Receipt') {
                $transaction = $row->voucher_type;
            } elseif ($row->voucher_type == 'Stock Reconciliation') {
                $transaction = $row->voucher_type;
                $voucherNo = $row->voucher_no;
            } else {
                $transaction = $row->ste_purpose;
                $voucherNo = $row->voucher_no;
            }

            if ($row->voucher_type == 'Delivery Note') {
                $refNo = $row->voucher_no;
            } elseif ($row->voucher_type == 'Purchase Receipt') {
                $voucherNo = $row->pr_voucher_no;
                $refNo = $voucherNo;
            } elseif ($row->voucher_type == 'Stock Entry') {
                $refNo = $row->ste_sales_order;
            } elseif ($row->voucher_type == 'Stock Reconciliation') {
                $refNo = $voucherNo;
            } else {
                $refNo = null;
            }

            $status = null;
            if (in_array($voucherNo, $overridedPs)) {
                $status = 'Override';
            }

            $dateModified = $row->ste_date_modified;
            $sessionUser = $row->ste_session_user;

            if ($dateModified and $dateModified != '--') {
                $dateModified = Carbon::parse($dateModified);
            }

            $voucherUrl = $row->voucher_type === 'Stock Entry'
                ? $this->erpWebDocumentUrl('stock-entry', $voucherNo)
                : null;
            $refUrl = null;
            if (Str::startsWith((string) $refNo, 'SO-')) {
                $refUrl = $this->erpWebDocumentUrl('sales-order', $refNo);
            } elseif (Str::startsWith((string) $refNo, 'DR-')) {
                $refUrl = $this->erpWebDocumentUrl('delivery-note', $refNo);
            }

            $list[] = [
                'voucher_no' => $voucherNo,
                'voucher_url' => $voucherUrl,
                'warehouse' => $row->warehouse,
                'transaction' => $transaction,
                'actual_qty' => $row->actual_qty * 1,
                'qty_after_transaction' => $row->qty_after_transaction * 1,
                'ref_no' => $refNo,
                'ref_url' => $refUrl,
                'date_modified' => $dateModified,
                'session_user' => $sessionUser,
                'posting_date' => $row->posting_date,
                'status' => $status,
            ];
        }

        return view('tbl_stock_ledger', compact('list', 'logs', 'itemCode'));
    }

    public function update_production_order_items($productionOrder)
    {
        if (! $productionOrder) {
            return;
        }

        $productionOrderItems = WorkOrderItem::where('parent', $productionOrder)->get();
        if ($productionOrderItems->isEmpty()) {
            return;
        }

        $itemCodes = $productionOrderItems->pluck('item_code')->unique()->values()->all();

        $transferredQtyByItem = StockEntry::query()
            ->from('tabStock Entry as ste')
            ->join('tabStock Entry Detail as sted', 'ste.name', 'sted.parent')
            ->where('ste.work_order', $productionOrder)
            ->where('ste.purpose', 'Material Transfer for Manufacture')
            ->where('ste.docstatus', 1)
            ->whereIn('sted.item_code', $itemCodes)
            ->selectRaw('sted.item_code, sum(sted.qty) as qty')
            ->groupBy('sted.item_code')
            ->pluck('qty', 'item_code');

        $returnedQtyByItem = DB::connection('mysql')
            ->table('tabStock Entry as ste')
            ->join('tabStock Entry Detail as sted', 'ste.name', 'sted.parent')
            ->where('ste.purpose', 'Material Transfer')
            ->where('ste.transfer_as', 'For Return')
            ->where('ste.work_order', $productionOrder)
            ->whereIn('sted.item_code', $itemCodes)
            ->where('ste.docstatus', 1)
            ->selectRaw('sted.item_code, sum(sted.qty) as qty')
            ->groupBy('sted.item_code')
            ->pluck('qty', 'item_code');

        foreach ($productionOrderItems as $row) {
            $transferredQty = (float) ($transferredQtyByItem[$row->item_code] ?? 0);
            $returnedQty = (float) ($returnedQtyByItem[$row->item_code] ?? 0);

            WorkOrderItem::where('parent', $productionOrder)
                ->where('item_code', $row->item_code)
                ->update(['transferred_qty' => $transferredQty, 'returned_qty' => $returnedQty]);
        }
    }

    public function dashboardData()
    {
        $user = Auth::user()->frappe_userid;
        $allowedWarehouses = $this->getAllowedWarehouseIds();

        $goodsInTransit = 0;
        if (in_array(WarehouseConstants::GOODS_IN_TRANSIT_FI, $allowedWarehouses->toArray())) {
            $feedbackedProductionOrdersMreq = DB::table('tabMaterial Request as so')
                ->join('tabMaterial Request Item as soi', 'soi.parent', 'so.name')
                ->join('tabWork Order as wo', 'wo.material_request', 'so.name')
                ->whereRaw('wo.production_item = soi.item_code')
                ->where('so.docstatus', 1)
                ->where('so.per_ordered', '<', 100)
                ->where('so.company', 'FUMACO Inc.')
                ->whereNotIn('so.status', ['Cancelled', 'Closed', 'Completed'])
                ->whereRaw('soi.ordered_qty < soi.qty')
                ->where('wo.produced_qty', '>', 0)
                ->where('wo.status', '!=', 'Stopped')
                ->where('wo.fg_warehouse', WarehouseConstants::GOODS_IN_TRANSIT_LOWER)
                ->pluck('wo.name')
                ->toArray();

            $feedbackedProductionOrders = DB::table('tabSales Order as so')
                ->join('tabSales Order Item as soi', 'soi.parent', 'so.name')
                ->join('tabWork Order as wo', 'wo.sales_order', 'so.name')
                ->whereRaw('wo.production_item = soi.item_code')
                ->where('so.docstatus', 1)
                ->where('so.per_delivered', '<', 100)
                ->where('so.company', 'FUMACO Inc.')
                ->whereNotIn('so.status', ['Cancelled', 'Closed', 'Completed'])
                ->whereRaw('soi.delivered_qty < soi.qty')
                ->where('wo.produced_qty', '>', 0)
                ->where('wo.status', '!=', 'Stopped')
                ->where('wo.fg_warehouse', WarehouseConstants::GOODS_IN_TRANSIT_LOWER)
                ->pluck('wo.name')
                ->toArray();

            $productionOrders = array_merge($feedbackedProductionOrdersMreq, $feedbackedProductionOrders);

            $goodsInTransit = StockEntry::query()
                ->from('tabStock Entry as ste')
                ->join('tabStock Entry Detail as sted', 'ste.name', 'sted.parent')
                ->where([
                    'ste.docstatus' => DocStatus::SUBMITTED,
                    'ste.purpose' => StockEntryConstants::PURPOSE_MANUFACTURE,
                    'ste.company' => WarehouseConstants::COMPANY_FUMACO,
                    'sted.status' => StockEntryConstants::STATUS_FOR_CHECKING,
                    'sted.t_warehouse' => WarehouseConstants::GOODS_IN_TRANSIT_LOWER,
                ])
                ->whereIn('ste.work_order', $productionOrders)
                ->count();
        }

        $pendingStockEntries = StockEntry::query()
            ->from('tabStock Entry as se')
            ->join('tabStock Entry Detail as sed', 'se.name', 'sed.parent')
            ->whereIn('sed.s_warehouse', $allowedWarehouses)
            ->where('se.docstatus', DocStatus::DRAFT)
            ->where('se.purpose', StockEntryConstants::PURPOSE_MATERIAL_ISSUE)
            ->where('se.issue_as', StockEntryConstants::ISSUE_AS_CUSTOMER_REPLACEMENT)
            ->count();

        return [
            'goods_in_transit' => $goodsInTransit,
            'p_replacements' => $pendingStockEntries,
        ];
    }

    public function set_reservation_as_expired()
    {
        return DB::table('tabStock Reservation')
            ->where('type', 'In-house')
            ->where('status', 'Active')
            ->whereDate('valid_until', '<=', now())
            ->update(['status' => 'Expired']); // Reservation status, not StockEntryConstants
    }

    public function getLowStockLevelItems(Request $request)
    {
        $user = Auth::user()->frappe_userid;
        $allowedWarehouses = $this->getAllowedWarehouseIds();

        $itemDefaultWarehouses = DB::table('tabItem Default')->whereIn('default_warehouse', $allowedWarehouses)->pluck('parent');

        $query = DB::table('tabItem as i')
            ->join('tabItem Reorder as ir', 'i.name', 'ir.parent')
            ->select('ir.name as id', 'i.item_code', 'i.description', 'ir.warehouse', 'ir.warehouse_reorder_level', 'i.stock_uom', 'ir.warehouse_reorder_qty', 'i.item_classification')
            ->whereIn('i.name', $itemDefaultWarehouses)
            ->get();

        $itemImages = ItemImages::query()->whereIn('parent', collect($query)->pluck('item_code'))->orderBy('idx', 'asc')->pluck('image_path', 'parent');

        $itemWarehousePairs = $query->map(fn ($a) => [$a->item_code, $a->warehouse])->unique()->values()->toArray();
        $actualQtyMap = $this->getActualQtyBulk($itemWarehousePairs);
        $onHandByItem = $this->getSellableOnHandQtyByItem(
            collect($query)->pluck('item_code')->unique()->filter()->values()->all()
        );

        $lowStockPairs = [];
        foreach ($query as $a) {
            $onHandQty = (float) ($onHandByItem[$a->item_code] ?? 0);
            if ($onHandQty <= (float) $a->warehouse_reorder_level) {
                $lowStockPairs[] = ['item_code' => $a->item_code, 'warehouse' => $a->warehouse];
            }
        }

        $existingMrMap = [];
        if (! empty($lowStockPairs)) {
            $dateFrom = now()->subDays(30)->format('Y-m-d');
            $dateTo = now()->format('Y-m-d');

            $existingMrs = DB::table('tabMaterial Request as mr')
                ->join('tabMaterial Request Item as mri', 'mr.name', 'mri.parent')
                ->where('mr.docstatus', '<', 2)
                ->where('mr.status', 'Pending')
                ->whereBetween('mr.transaction_date', [$dateFrom, $dateTo])
                ->where(function ($q) use ($lowStockPairs) {
                    foreach ($lowStockPairs as $pair) {
                        $q->orWhere(function ($sub) use ($pair) {
                            $sub
                                ->where('mri.item_code', $pair['item_code'])
                                ->where('mri.warehouse', $pair['warehouse']);
                        });
                    }
                })
                ->select('mr.name', 'mri.item_code', 'mri.warehouse')
                ->get();

            foreach ($existingMrs as $row) {
                $key = "{$row->item_code}-{$row->warehouse}";
                $existingMrMap[$key] = $row->name;
            }
        }

        $lowLevelStocks = [];
        foreach ($query as $a) {
            $key = "{$a->item_code}-{$a->warehouse}";
            $actualQty = $actualQtyMap[$key] ?? 0;
            $onHandQty = (float) ($onHandByItem[$a->item_code] ?? 0);

            if ($onHandQty <= (float) $a->warehouse_reorder_level) {
                $existingMr = $existingMrMap[$key] ?? null;

                $itemImage = Arr::get($itemImages, $a->item_code) ? '/img/'.$itemImages[$a->item_code] : '/icon/no-img.png';
                $itemImage = $this->base64Image($itemImage);

                $lowLevelStocks[] = [
                    'id' => $a->id,
                    'item_code' => $a->item_code,
                    'description' => $a->description,
                    'item_classification' => $a->item_classification,
                    'stock_uom' => $a->stock_uom,
                    'warehouse' => $a->warehouse,
                    'warehouse_reorder_level' => $a->warehouse_reorder_level,
                    'warehouse_reorder_qty' => $a->warehouse_reorder_qty,
                    'actual_qty' => $actualQty,
                    'on_hand_qty' => $onHandQty,
                    'image' => $itemImage,
                    'existing_mr' => $existingMr,
                ];
            }
        }

        // Get current page form url e.x. &page=1
        $currentPage = LengthAwarePaginator::resolveCurrentPage();
        // Create a new Laravel collection from the array data
        $itemCollection = collect($lowLevelStocks);
        // Define how many items we want to be visible in each page
        $perPage = 10;
        // Slice the collection to get the items to display in current page
        $currentPageItems = $itemCollection->slice(($currentPage * $perPage) - $perPage, $perPage)->all();
        // Create our paginator and pass it to the view
        $paginatedItems = new LengthAwarePaginator($currentPageItems, count($itemCollection), $perPage);
        // set url path for generted links
        $paginatedItems->setPath($request->url());

        $lowLevelStocks = $paginatedItems;

        return view('tbl_low_level_stocks', compact('lowLevelStocks'));
    }

    public function getReservedItems(Request $request)
    {
        $user = Auth::user()->frappe_userid;
        $allowedWarehouses = $this->getAllowedWarehouseIds();
        $warehouses = collect($allowedWarehouses)->filter()->sort()->values();
        $requestedWarehouse = (string) $request->input('warehouse', '');
        $selectedWarehouse = $warehouses->contains($requestedWarehouse) ? $requestedWarehouse : '';

        $q = DB::table('tabStock Reservation as sr')
            ->join('tabItem as ti', 'sr.item_code', 'ti.name')
            ->whereIn('sr.warehouse', $allowedWarehouses)
            ->when($selectedWarehouse !== '', function ($query) use ($selectedWarehouse) {
                return $query->where('sr.warehouse', $selectedWarehouse);
            })
            ->whereNotIn('sr.status', ['Cancelled', 'Expired'])
            ->orderBy('sr.creation', 'desc')
            ->select(
                'sr.item_code',
                'sr.reserve_qty as qty',
                'sr.warehouse',
                'sr.description',
                'sr.stock_uom',
                'ti.item_classification',
                'sr.type as reservation_type',
                'sr.sales_person as sales_person_name',
                'sr.project as project_name',
                'sr.valid_until',
                'sr.status'
            )
            ->get();

        $itemImages = ItemImages::query()->whereIn('parent', collect($q)->pluck('item_code'))->orderBy('idx', 'asc')->pluck('image_path', 'parent');

        $list = [];
        foreach ($q as $row) {
            // $itemImagePath = ItemImages::query()->where('parent', $row->item_code)->orderBy('idx', 'asc')->first();
            $image = Arr::get($itemImages, $row->item_code) ? '/img/'.$itemImages[$row->item_code] : '/icon/no-img.png';
            $image = $this->base64Image($image);

            $list[] = [
                'item_code' => $row->item_code,
                'item_classification' => $row->item_classification,
                'description' => $row->description,
                'qty' => $row->qty * 1,
                'warehouse' => $row->warehouse,
                'stock_uom' => $row->stock_uom,
                'image' => $image,
                'reservation_type' => $row->reservation_type,
                'sales_person' => $row->sales_person_name,
                'project' => $row->project_name,
                'valid_until' => $row->valid_until,
                'status' => $row->status,
            ];
        }

        // Get current page form url e.x. &page=1
        $currentPage = LengthAwarePaginator::resolveCurrentPage();
        // Create a new Laravel collection from the array data
        $itemCollection = collect($list);
        // Define how many items we want to be visible in each page
        $perPage = 10;
        // Slice the collection to get the items to display in current page
        $currentPageItems = $itemCollection->slice(($currentPage * $perPage) - $perPage, $perPage)->all();
        // Create our paginator and pass it to the view
        $paginatedItems = new LengthAwarePaginator($currentPageItems, count($itemCollection), $perPage);
        // set url path for generted links
        $paginatedItems->setPath($request->url());
        $paginatedItems->appends(['warehouse' => $selectedWarehouse]);

        $list = $paginatedItems;

        return view('reserved_items', compact('list', 'warehouses', 'selectedWarehouse'));
    }

    public function invAccuracyChart($year)
    {
        $user = Auth::user()->frappe_userid;
        $allowedWarehouses = $this->getAllowedWarehouseIds();

        $months = ['0', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        $monthNo = (int) ($year == date('Y') ? date('m') : 12);

        $allAudits = DB::table('tabMonthly Inventory Audit')
            ->whereIn('warehouse', $allowedWarehouses)
            ->select('name', 'item_classification', 'average_accuracy_rate', 'warehouse', 'percentage_sku', DB::raw('MONTH(`from`) as month_no'))
            ->whereYear('from', $year)
            ->whereMonth('from', '>=', 1)
            ->whereMonth('from', '<=', $monthNo)
            ->where('docstatus', '<', 2)
            ->get();

        $byMonth = $allAudits->groupBy('month_no');
        $chartData = [];
        for ($monthIndex = 1; $monthIndex <= $monthNo; $monthIndex++) {
            $monthRows = $byMonth->get($monthIndex, collect());
            $invAudit = $monthRows->map(function ($row) {
                $arr = (array) $row;
                unset($arr['month_no']);

                return (object) $arr;
            })->values()->all();
            $average = $monthRows->isEmpty() ? null : $monthRows->avg('average_accuracy_rate');

            $chartData[] = [
                'month_no' => $monthIndex,
                'month' => $months[$monthIndex],
                'audit_per_month' => $invAudit,
                'average' => $average !== null ? round($average, 2) : null,
            ];
        }

        return response()->json($chartData);
    }

    public function monthly_inventory_audit(Request $request)
    {
        $assignedConsignmentStore = AssignedWarehouses::where('parent', Auth::user()->frappe_userid)->pluck('warehouse');

        $from = $request->date ? Carbon::parse(explode(' - ', $request->date)[0]) : now()->subDays(30);
        $to = $request->date ? Carbon::parse(explode(' - ', $request->date)[1]) : now();

        $invAudit = DB::table('tabMonthly Inventory Audit')
            ->whereIn('warehouse', $assignedConsignmentStore)
            ->where('docstatus', 1)
            ->whereDate('from', '>=', $from)
            ->whereDate('to', '<=', $to)
            ->when($request->search, function ($query) use ($request) {
                return $query->where('name', 'like', '%'.$request->search.'%');
            })
            ->when($request->store, function ($query) use ($request) {
                return $query->where('warehouse', $request->store);
            })
            ->select('name', 'warehouse', 'from', 'to', 'audited_by', 'employee_name', 'average_accuracy_rate')
            ->orderBy('creation', 'desc')
            ->paginate(20);

        return view('monthly_inv_audit', compact('invAudit', 'assignedConsignmentStore'));
    }

    public function returns()
    {
        return view('returns');
    }

    // /replacements
    public function replacements(Request $request)
    {
        if (! $request->arr) {
            return view('replacement');
        }

        $user = Auth::user()->frappe_userid;
        $allowedWarehouses = $this->getAllowedWarehouseIds();

        $q = StockEntry::query()
            ->from('tabStock Entry as se')
            ->join('tabStock Entry Detail as sed', 'se.name', 'sed.parent')
            ->whereIn('sed.s_warehouse', $allowedWarehouses)
            ->where('se.docstatus', 0)
            ->where('se.purpose', 'Material Issue')
            ->where('se.issue_as', 'Customer Replacement')
            ->select('sed.status', 'sed.validate_item_code', 'se.sales_order_no', 'sed.parent', 'sed.name', 'sed.t_warehouse', 'sed.s_warehouse', 'sed.item_code', 'sed.description', 'sed.uom', 'sed.qty', 'sed.owner', 'se.material_request', 'se.creation', 'se.delivery_date', 'se.issue_as')
            ->orderBy('se.creation', 'desc')
            ->orderByRaw("FIELD(sed.status, 'For Checking', 'Issued') ASC")
            ->get();

        $materialRequestNames = $q->where('material_request', '!=', null)->pluck('material_request')->unique()->filter()->values()->toArray();
        $salesOrderNos = $q->where('sales_order_no', '!=', null)->pluck('sales_order_no')->unique()->filter()->values()->toArray();
        $itemCodes = $q->pluck('item_code')->unique()->values()->toArray();
        $ownerIdentifiers = $q->pluck('owner')->unique()->filter()->values()->toArray();
        $warehouses = $q->pluck('s_warehouse')->unique()->filter()->values()->toArray();

        $mrCustomers = [];
        $mrRefs = [];
        if (! empty($materialRequestNames)) {
            $mrRows = DB::table('tabMaterial Request')
                ->whereIn('name', $materialRequestNames)
                ->select('name', 'customer')
                ->get();
            foreach ($mrRows as $row) {
                $mrCustomers[$row->name] = $row->customer;
                $mrRefs[$row->name] = $row->name;
            }
        }

        $soRecords = SalesOrder::query()
            ->whereIn('name', $salesOrderNos)
            ->get()
            ->keyBy('name');

        $partNosQuery = ItemSupplier::query()
            ->whereIn('parent', $itemCodes)
            ->select('parent', DB::raw('GROUP_CONCAT(supplier_part_no) as supplier_part_nos'))
            ->groupBy('parent')
            ->pluck('supplier_part_nos', 'parent')
            ->toArray();

        $ownerNames = User::query()
            ->whereIn('wh_user', $ownerIdentifiers)
            ->pluck('full_name', 'wh_user')
            ->toArray();

        $itemWarehousePairs = $q->map(fn ($d) => [$d->item_code, $d->s_warehouse])->unique()->values()->toArray();
        $availableQtyMap = $this->getAvailableQtyBulk($itemWarehousePairs);

        $parentWarehouses = $this->getWarehouseParentsBulk($warehouses);

        $list = [];
        foreach ($q as $d) {
            $availableQty = $availableQtyMap["{$d->item_code}-{$d->s_warehouse}"] ?? 0;

            if ($d->material_request) {
                $refNo = $mrRefs[$d->material_request] ?? null;
                $customer = $mrCustomers[$d->material_request] ?? null;
            } else {
                $soRecord = $soRecords[$d->sales_order_no] ?? null;
                $refNo = $soRecord ? $soRecord->name : null;
                $customer = $soRecord ? $soRecord->customer : null;
            }

            $partNos = Arr::get($partNosQuery, $d->item_code, '');

            $owner = Arr::get($ownerNames, $d->owner, null);
            $parentWarehouse = Arr::get($parentWarehouses, $d->s_warehouse, null);

            $list[] = [
                'customer' => $customer,
                'item_code' => $d->item_code,
                'description' => $d->description,
                's_warehouse' => $d->s_warehouse,
                't_warehouse' => $d->t_warehouse,
                'uom' => $d->uom,
                'name' => $d->name,
                'owner' => $owner,
                'parent' => $d->parent,
                'part_nos' => $partNos,
                'qty' => $d->qty,
                'validate_item_code' => $d->validate_item_code,
                'status' => $d->status,
                'available_qty' => $availableQty,
                'ref_no' => $refNo,
                'issue_as' => $d->issue_as,
                'parent_warehouse' => $parentWarehouse,
                'creation' => Carbon::parse($d->creation)->format('M-d-Y h:i:A'),
                'delivery_date' => ($d->delivery_date) ? Carbon::parse($d->delivery_date)->format('M-d-Y') : null,
                'delivery_status' => ($d->delivery_date) ? ((Carbon::parse($d->delivery_date) < now()) ? 'late' : null) : null,
            ];
        }

        return response()->json(['records' => $list]);
    }

    public function feedbackedInTransit(Request $request)
    {
        if (! $request->arr) {
            return view('goods_in_transit');
        }

        $list = [];
        $user = Auth::user()->frappe_userid;
        $allowedWarehouses = $this->getAllowedWarehouseIds();

        if (in_array(WarehouseConstants::GOODS_IN_TRANSIT_FI, collect($allowedWarehouses)->toArray())) {
            // Get List of Transfered from In Transit to Finished Goods
            $stesToFg = StockEntry::query()->where('docstatus', '<', 2)->where('company', 'FUMACO Inc.')->where('from_warehouse', 'Goods in Transit - FI')->where('to_warehouse', 'Finished Goods - FI')->where('purpose', 'Material Transfer')->get()->groupBy('docstatus');

            $transferredToFg = data_get($stesToFg, 1) ? collect($stesToFg[1])->pluck('name')->unique() : [];
            $draftFg = [];
            if (Arr::has($stesToFg, 0)) {
                $draftFg = collect($stesToFg[0])->groupBy('reference_no')->map(function ($group) {
                    return $group[0];
                });
            }

            $salesOrders = DB::table('tabSales Order as so')
                ->join('tabSales Order Item as soi', 'soi.parent', 'so.name')
                ->join('tabWork Order as wo', 'wo.sales_order', 'so.name')
                ->join('tabStock Entry as ste', 'ste.work_order', 'wo.name')
                ->join('tabStock Entry Detail as sted', 'sted.parent', 'ste.name')
                ->where('ste.purpose', 'Manufacture')
                ->where('ste.docstatus', 1)
                ->where('ste.company', 'FUMACO Inc.')
                ->where('sted.t_warehouse', 'Goods in Transit - FI')
                ->whereRaw('wo.production_item = soi.item_code')
                ->where('so.docstatus', 1)
                ->where('so.per_delivered', '<', 100)
                ->where('so.company', 'FUMACO Inc.')
                ->whereNotIn('so.status', ['Cancelled', 'Closed', 'Completed'])
                ->whereRaw('soi.delivered_qty < soi.qty')
                ->where('wo.produced_qty', '>', 0)
                ->where('wo.status', '!=', 'Stopped')
                ->where('wo.fg_warehouse', WarehouseConstants::GOODS_IN_TRANSIT_LOWER)
                ->when($transferredToFg, function ($query) use ($transferredToFg) {
                    return $query->whereNotIn('soi.name', $transferredToFg);
                })
                ->select('so.name as so_name', 'so.customer', 'wo.sales_order as wo_so', 'wo.name as name', 'wo.owner', 'wo.production_item as production_item', 'wo.modified', 'soi.name as soi_name', 'soi.item_code as soi_item_code', 'so.status as so_status', 'soi.qty as so_qty', 'wo.produced_qty as qty', 'soi.delivered_qty', 'so.creation', 'soi.item_code', 'soi.description', 'soi.uom', 'sted.name as sted_name', 'sted.status as sted_status', 'sted.date_modified', 'sted.session_user', 'sted.qty as ste_qty', 'ste.name as ste_name');

            $q = DB::table('tabMaterial Request as so')
                ->join('tabMaterial Request Item as soi', 'soi.parent', 'so.name')
                ->join('tabWork Order as wo', 'wo.material_request', 'so.name')
                ->join('tabStock Entry as ste', 'ste.work_order', 'wo.name')
                ->join('tabStock Entry Detail as sted', 'sted.parent', 'ste.name')
                ->where('ste.purpose', 'Manufacture')
                ->where('ste.docstatus', 1)
                ->where('ste.company', 'FUMACO Inc.')
                ->where('sted.t_warehouse', 'Goods in Transit - FI')
                ->whereRaw('wo.production_item = soi.item_code')
                ->where('so.docstatus', 1)
                ->where('so.per_ordered', '<', 100)
                ->where('so.company', 'FUMACO Inc.')
                ->whereNotIn('so.status', ['Cancelled', 'Closed', 'Completed'])
                ->whereRaw('soi.ordered_qty < soi.qty')
                ->where('wo.produced_qty', '>', 0)
                ->where('wo.status', '!=', 'Stopped')
                ->where('wo.fg_warehouse', WarehouseConstants::GOODS_IN_TRANSIT_LOWER)
                ->when($transferredToFg, function ($query) use ($transferredToFg) {
                    return $query->whereNotIn('soi.name', $transferredToFg);
                })
                ->select('so.name as so_name', 'so.customer', 'wo.material_request as wo_so', 'wo.name as name', 'wo.owner', 'wo.production_item as production_item', 'wo.modified', 'soi.name as soi_name', 'soi.item_code as soi_item_code', 'so.status as so_status', 'soi.qty as so_qty', 'wo.produced_qty as qty', 'soi.ordered_qty as delivered_qty', 'so.creation', 'soi.item_code', 'soi.description', 'soi.uom', 'sted.name as sted_name', 'sted.status as sted_status', 'sted.date_modified', 'sted.session_user', 'sted.qty as ste_qty', 'ste.name as ste_name')
                ->unionAll($salesOrders)
                ->orderBy('creation', 'desc')
                ->get();

            $productionOrders = collect($q)->pluck('name');

            $mesFeedbackLogs = DB::connection('mysql_mes')
                ->table('feedbacked_logs')
                ->whereIn('production_order', $productionOrders)
                ->where('status', 'Submitted')
                ->select('ste_no', DB::raw('CONCAT(transaction_date, " ", transaction_time) as feedback_date'), 'feedbacked_qty', 'created_by')
                ->orderByDesc('last_modified_at')
                ->get()
                ->groupBy('ste_no');

            $owners = User::query()->whereIn('wh_user', collect($q)->pluck('owner'))->pluck('full_name', 'wh_user');

            $itemCodes = collect($q)->pluck('item_code')->unique()->values()->all();
            $partNosByItem = ItemSupplier::query()->whereIn('parent', $itemCodes)->get()->groupBy('parent');

            foreach ($q as $d) {
                $feedbackDate = Carbon::parse($d->modified)->format('M. d, Y - h:i A');
                $feedbackQty = 0;
                $feedbackBy = null;
                if (Arr::has($mesFeedbackLogs, $d->ste_name)) {
                    $feedbackDetails = $mesFeedbackLogs[$d->ste_name][0];
                    $feedbackDate = Carbon::parse($feedbackDetails->feedback_date)->format('M. d, Y - h:i A');
                    $feedbackQty = $feedbackDetails->feedbacked_qty;
                    $feedbackBy = $feedbackDetails->created_by;
                }

                $durationInTransit = $dateConfirmed = $receivedBy = null;

                $stedName = $d->sted_name;
                $stedStatus = $d->sted_status == 'For Checking' ? 'Pending to Receive' : $d->sted_status;
                if (in_array($stedStatus, ['Received', 'Issued'])) {
                    $dateConfirmed = Carbon::parse($d->date_modified);
                    $receivedBy = $d->session_user;
                    $durationInTransit = Carbon::parse($dateConfirmed)->diff(now())->days.' Day(s)';
                }

                $partNos = collect($partNosByItem->get($d->item_code, []))->pluck('supplier_part_no')->implode(', ');

                $owner = Arr::get($owners, $d->owner, $d->owner);
                $owner = ucwords(str_replace('.', ' ', explode('@', $owner)[0]));
                $feedbackBy = ucwords(str_replace('.', ' ', explode('@', $feedbackBy)[0]));
                $receivedBy = ucwords(str_replace('.', ' ', explode('@', $receivedBy)[0]));

                $list[] = [
                    'creation' => $d->creation,
                    'item_code' => $d->item_code,
                    'description' => strip_tags($d->description),
                    'uom' => $d->uom,
                    'name' => $d->name,  // work/production order number
                    'reference' => $d->so_name,  // sales_order
                    'owner' => $owner,
                    'qty' => number_format($d->ste_qty),
                    'feedback_qty' => $feedbackQty,
                    'feedback_date' => $feedbackDate,
                    'feedback_by' => $feedbackBy,
                    'received_by' => $receivedBy,
                    'duration_in_transit' => $durationInTransit,
                    'date_confirmed' => $dateConfirmed ? $dateConfirmed->format('M. d, Y - h:i A') : null,
                    'status' => $stedStatus,
                    'sted_name' => $stedName,
                    'soi_name' => $d->soi_name,
                    'customer' => $d->customer,
                    'reference_to_fg' => $stedStatus == 'Issued' ? optional(data_get($draftFg, $d->soi_name))->name : null,
                ];
            }
        }

        $list = collect($list)->sortByDesc('creation')->values()->all();

        return response()->json(['records' => $list]);
    }

    // /in_transit/receive
    public function receiveTransitStocks(Request $request, $id)
    {
        DB::beginTransaction();
        try {
            $update = [
                'status' => 'Received',
                'modified' => now()->toDateTimeString(),
                'date_modified' => now()->toDateTimeString(),
                'modified_by' => Auth::user()->wh_user,
                'session_user' => Auth::user()->wh_user,
            ];

            StockEntryDetail::query()->where('name', $id)->update($update);

            DB::commit();

            return ApiResponse::successLegacy('Stocks Received!');
        } catch (\Throwable $th) {
            Log::error('MainController receiveTransitStocks failed', [
                'id' => $id,
                'message' => $th->getMessage(),
                'trace' => $th->getTraceAsString(),
            ]);
            DB::rollback();

            return ApiResponse::failureLegacy('An error occured. Please try again.');
        }
    }

    // /in_transit/transfer
    public function transferTransitStocks($id, Request $request)
    {
        $doctype = $request->reference_doctype == 'SO' ? 'tabStock Entry' : 'tabMaterial Request';
        $doctypeChild = $request->reference_doctype == 'SO' ? 'tabStock Entry Detail' : 'tabMaterial Request Item';

        $stockEntryDetail = DB::table("$doctype as ste")
            ->join("$doctypeChild as sted", 'sted.parent', 'ste.name')
            ->leftJoin('tabItem Images as img', function ($query) {
                $query->on('img.parent', 'sted.item_code');
            })
            ->where('sted.name', $id)
            ->select('ste.*', 'sted.*', 'img.image_path as image')
            ->first();

        if (! $stockEntryDetail) {
            return ApiResponse::failureLegacy('Stock Entry not found.');
        }

        $image = $stockEntryDetail->image ? $stockEntryDetail->image : '/icon/no-img.png';

        $salesOrder = SalesOrder::query()->where('name', $stockEntryDetail->sales_order_no)->first();

        if (! $salesOrder) {
            return ApiResponse::failureLegacy('Sales Order '.$stockEntryDetail->sales_order_no.' not found.');
        }

        // Commit DB update first so we never have "ERP succeeds but DB rolls back". If ERP fails we compensate.
        DB::beginTransaction();
        try {
            DB::table($doctypeChild)->where('name', $id)->update([
                'status' => 'Issued',
                'modified' => now()->toDateTimeString(),
                'modified_by' => Auth::user()->wh_user,
            ]);
            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();
            Log::error('MainController transferTransitStocks DB update failed', ['id' => $id, 'message' => $e->getMessage()]);

            return ApiResponse::failureLegacy('An error occured. Please try again.');
        }

        $response = $this->erpPost('Stock Entry', [
            'doctype' => 'Stock Entry',
            'purpose' => 'Material Transfer',
            'stock_entry_type' => 'Material Transfer',
            'docstatus' => 0,
            'item_status' => 'For Checking',
            'company' => 'FUMACO Inc.',
            'order_from' => 'Other Reference',
            'transfer_as' => 'Internal Transfer',
            'reference_no' => $request->ref_no,
            'from_warehouse' => 'Goods in Transit - FI',
            'to_warehouse' => 'Finished Goods - FI',
            'owner' => Auth::user()->wh_user,
            'items' => [
                [
                    'item_code' => $stockEntryDetail->item_code,
                    'qty' => $stockEntryDetail->qty,
                    'transfer_qty' => $stockEntryDetail->transfer_qty,
                    's_warehouse' => 'Goods in Transit - FI',
                    't_warehouse' => 'Finished Goods - FI',
                ],
            ],
        ]);

        if (! Arr::has($response, 'data')) {
            // Compensate: revert local detail status so DB is not left "Issued" without ERP record
            DB::beginTransaction();
            try {
                DB::table($doctypeChild)->where('name', $id)->update([
                    'status' => StockEntryConstants::STATUS_FOR_CHECKING,
                    'modified' => now()->toDateTimeString(),
                    'modified_by' => Auth::user()->wh_user,
                ]);
                DB::commit();
            } catch (Exception $e) {
                DB::rollBack();
                Log::error('MainController transferTransitStocks compensate revert failed', ['id' => $id, 'message' => $e->getMessage()]);
            }

            return ApiResponse::failureLegacy('An error occured. Please try again.');
        }

        $data = $response['data'];

        $emailData = [
            'id' => $data['name'],
            'uom' => $stockEntryDetail->uom,
            'user' => Auth::user()->wh_user,
            'image' => $image,
            'status' => 'For Checking',
            'purpose' => 'Material Transfer',
            'item_code' => $stockEntryDetail->item_code,
            'description' => $stockEntryDetail->description,
            'transfer_qty' => $stockEntryDetail->transfer_qty,
            'transaction_date' => now()->format('M. d, Y'),
            'source_warehouse' => $data['from_warehouse'],
            'target_warehouse' => $data['to_warehouse'],
        ];

        $emailSent = 1;
        try {
            Mail::mailer('local_mail')->send('mail_template.transit_to_fg', $emailData, function ($message) use ($salesOrder) {
                $message->to($salesOrder->owner);
                $message->subject('AthenaERP - Material Transfer');
            });
        } catch (\Throwable $th) {
            $emailSent = 0;
        }

        return ApiResponse::successLegacy('Stock Entry created!', ['email_sent' => $emailSent]);
    }

    public function createMaterialRequest($id)
    {
        DB::beginTransaction();
        try {
            $now = now();
            // Lock latest row so concurrent requests serialize; prevents duplicate MR name from same max(name)
            $latestRow = DB::table('tabMaterial Request')->orderBy('name', 'desc')->lockForUpdate()->first();
            $latestMr = $latestRow?->name ?? 'PREQ-00000';
            $latestMrExploded = explode('-', $latestMr);
            $newId = (int) ($latestMrExploded[1] ?? 0) + 1;
            $newId = str_pad($newId, 5, '0', STR_PAD_LEFT);
            $newId = 'PREQ-'.$newId;

            $itemDetails = DB::table('tabItem as i')->join('tabItem Reorder as ir', 'i.name', 'ir.parent')->where('ir.name', $id)->first();

            if (! $itemDetails) {
                return ApiResponse::failure('Item <b>'.$id.'</b> not found.');
            }

            if ($itemDetails->is_stock_item == 0) {
                return ApiResponse::failure('Item  <b>'.$itemDetails->item_code.'</b> is not a stock item.');
            }

            $actualQty = $this->getActualQty($itemDetails->item_code, $itemDetails->warehouse);

            $mr = [
                'name' => $newId,
                'creation' => $now->toDateTimeString(),
                'modified' => $now->toDateTimeString(),
                'modified_by' => Auth::user()->wh_user,
                'owner' => Auth::user()->wh_user,
                'docstatus' => 0,
                'naming_series' => 'PREQ-',
                'title' => $itemDetails->material_request_type,
                'transaction_date' => $now->toDateTimeString(),
                'status' => 'Pending',
                'company' => 'FUMACO Inc.',
                'schedule_date' => now()->addDays(7)->format('Y-m-d'),
                'material_request_type' => $itemDetails->material_request_type,
                'purchase_request' => 'Local',
                'notes00' => 'Generated from AthenaERP',
            ];

            $mrItem = [
                'name' => 'ath'.uniqid(),
                'creation' => $now->toDateTimeString(),
                'modified' => $now->toDateTimeString(),
                'modified_by' => Auth::user()->wh_user,
                'owner' => Auth::user()->wh_user,
                'docstatus' => 0,
                'parent' => $newId,
                'parentfield' => 'items',
                'parenttype' => 'Material Request',
                'idx' => 1,
                'stock_qty' => abs($itemDetails->warehouse_reorder_qty),
                'qty' => abs($itemDetails->warehouse_reorder_qty),
                'actual_qty' => $actualQty,
                'schedule_date' => now()->addDays(7)->format('Y-m-d'),
                'item_name' => $itemDetails->item_name,
                'stock_uom' => $itemDetails->stock_uom,
                'warehouse' => $itemDetails->warehouse,
                'uom' => $itemDetails->stock_uom,
                'description' => $itemDetails->description,
                'conversion_factor' => 1,
                'item_code' => $itemDetails->item_code,
                'item_group' => $itemDetails->item_group,
            ];

            DB::table('tabMaterial Request')->insert($mr);
            DB::table('tabMaterial Request Item')->insert($mrItem);

            DB::commit();

            return ApiResponse::success('Material Request for <b>'.$itemDetails->item_code.'</b> has been created.');
        } catch (Exception $e) {
            Log::error('MainController createMaterialRequest failed', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            DB::rollback();

            return ApiResponse::failure('Error creating transaction. Please contact your system administrator.');
        }
    }

    public function consignmentWarehouses(Request $request)
    {
        return Warehouse::query()
            ->where('disabled', 0)
            ->where('is_group', 0)
            ->where('parent_warehouse', WarehouseConstants::P2_CONSIGNMENT_PARENT)
            ->when($request->q, function ($query) use ($request) {
                return $query->where('name', 'like', '%'.$request->q.'%');
            })
            ->select('name as id', 'name as text')
            ->orderBy('modified', 'desc')
            ->limit(10)
            ->get();
    }

    // /create_feedback
    public function createFeedback(Request $request)
    {
        try {
            $now = now();
            $productionOrder = $request->production_order;
            $existingSteTransfer = StockEntry::where('work_order', $productionOrder)
                ->where('purpose', 'Material Transfer for Manufacture')
                ->where('docstatus', 1)
                ->exists();

            if (! $existingSteTransfer) {
                throw new Exception('Materials Unavailable');
            }

            if ($request->fg_completed_qty <= 0) {
                throw new Exception('Please enter received qty');
            }

            $productionOrderDetails = WorkOrder::with('items')->find($productionOrder);
            $mesProductionOrderDetails = MESProductionOrder::find($productionOrder);

            if (! $productionOrderDetails || ! $mesProductionOrderDetails) {
                throw new Exception("Production Order $productionOrder not found.");
            }

            $itemCode = $mesProductionOrderDetails->item_code;
            if ($itemCode != $request->barcode) {
                throw new Exception("Invalid barcode for $itemCode.");
            }

            $producedQty = $productionOrderDetails->produced_qty + $request->fg_completed_qty;

            if ($producedQty >= (int) $productionOrderDetails->qty && $productionOrderDetails->material_transferred_for_manufacturing > 0) {
                $pendingMtfmCount = StockEntry::where('work_order', $productionOrder)->where('purpose', 'Material Transfer for Manufacture')->where('docstatus', 0)->count();

                if ($pendingMtfmCount) {
                    throw new Exception('There are pending material request for issue.');
                }
            }

            $remainingForFeedback = $mesProductionOrderDetails->produced_qty - $mesProductionOrderDetails->feedback_qty;
            if ($remainingForFeedback < $request->fg_completed_qty) {
                throw new Exception("Received quantity cannot be greater than <b>$remainingForFeedback</b>");
            }

            $remarksOverride = $producedQty > $mesProductionOrderDetails->produced_qty ? 'Override' : null;

            if (! $mesProductionOrderDetails->is_stock_item) {
                return redirect('/create_bundle_feedback/'.$productionOrder.'/'.$request->fg_completed_qty);
            }

            $docstatus = $mesProductionOrderDetails->fg_warehouse == 'P2 - Housing Temporary - FI' ? 1 : 0;

            $productionOrderItems = app(ProductionController::class)->feedbackProductionOrderItems($productionOrder, $mesProductionOrderDetails->qty_to_manufacture, $request->fg_completed_qty);

            if (! $productionOrderItems) {
                throw new Exception('No items found.');
            }

            $stockEntryDetail = [];
            foreach ($productionOrderItems as $item) {
                $qty = $item['required_qty'];

                $childItemCode = $item['item_code'];

                $stockEntryDetail[] = [
                    'transfer_qty' => $qty,
                    'qty' => $qty,
                    'expense_account' => 'Cost of Goods Sold - FI',
                    's_warehouse' => $productionOrderDetails->wip_warehouse,
                    'cost_center' => 'Main - FI',
                    'item_code' => $childItemCode,
                ];
            }

            $stockEntryDetail[] = [
                'expense_account' => 'Cost of Goods Sold - FI',
                'cost_center' => 'Main - FI',
                'item_code' => $productionOrderDetails->production_item,
                't_warehouse' => $mesProductionOrderDetails->fg_warehouse,
                'transfer_qty' => (float) $request->fg_completed_qty,
                'qty' => (float) $request->fg_completed_qty,
            ];

            $stockEntryData = [
                'naming_series' => 'STE-',
                'docstatus' => $docstatus,
                'fg_completed_qty' => (float) $request->fg_completed_qty,
                'to_warehouse' => $productionOrderDetails->fg_warehouse,
                'company' => 'FUMACO Inc.',
                'bom_no' => $productionOrderDetails->bom_no,
                'project' => $productionOrderDetails->project,
                'work_order' => $productionOrder,
                'purpose' => 'Manufacture',
                'stock_entry_type' => 'Manufacture',
                'material_request' => $productionOrderDetails->material_request,
                'item_status' => 'Issued',
                'sales_order_no' => $mesProductionOrderDetails->sales_order,
                'transfer_as' => 'Internal Transfer',
                'item_classification' => $productionOrderDetails->item_classification,
                'so_customer_name' => $mesProductionOrderDetails->customer,
                'order_type' => $mesProductionOrderDetails->classification,
                'items' => $stockEntryDetail,
            ];

            $manufacturedQty = $mesProductionOrderDetails->feedback_qty + $request->fg_completed_qty;
            $status = $manufacturedQty == $productionOrderDetails->qty ? 'Completed' : $mesProductionOrderDetails->status;

            $productionDataMes = [
                'last_modified_at' => $now->toDateTimeString(),
                'last_modified_by' => Auth::user()->wh_user,
                'feedback_qty' => $manufacturedQty,
                'remarks' => $remarksOverride,
            ];

            if ($status == 'Completed') {
                $productionDataMes['status'] = 'Completed';
            }

            // Save previous state for compensation if ERP fails (avoid "DB commits but storage fails" without revert)
            $previousMesFeedbackQty = $mesProductionOrderDetails->feedback_qty;
            $previousMesStatus = $mesProductionOrderDetails->status;
            $previousMesRemarks = $mesProductionOrderDetails->remarks ?? null;
            $jobTicketRows = $remarksOverride == 'Override'
                ? DB::connection('mysql')->table('job_ticket')->where('production_order', $productionOrderDetails->name)->where('status', '!=', 'Completed')->get()
                : collect();

            if ($remarksOverride == 'Override') {
                DB::connection('mysql')
                    ->table('job_ticket')
                    ->where('production_order', $productionOrderDetails->name)
                    ->where('status', '!=', 'Completed')
                    ->update([
                        'completed_qty' => $manufacturedQty,
                        'remarks' => $remarksOverride,
                        'status' => 'Completed',
                        'last_modified_by' => Auth::user()->wh_user,
                    ]);
            }

            DB::connection('mysql_mes')->table('production_order')->where('production_order', $productionOrderDetails->name)->update($productionDataMes);
            app(ProductionController::class)->insertProductionScrap($productionOrderDetails->name, $request->fg_completed_qty);

            $itemCode = $productionOrderDetails->production_item;
            $feedbackedTimelogs = [
                'production_order' => $mesProductionOrderDetails->production_order,
                'item_code' => $itemCode,
                'item_name' => $productionOrderDetails->item_name,
                'feedbacked_qty' => $request->fg_completed_qty,
                'from_warehouse' => $productionOrderDetails->wip_warehouse,
                'to_warehouse' => $mesProductionOrderDetails->fg_warehouse,
                'transaction_date' => $now->format('Y-m-d'),
                'transaction_time' => $now->format('G:i:s'),
                'created_at' => $now->toDateTimeString(),
                'created_by' => Auth::user()->wh_user,
            ];

            $feedbackLogId = DB::connection('mysql_mes')->table('feedbacked_logs')->insertGetId($feedbackedTimelogs, 'feedbacked_log_id');

            $stockEntryResponse = $this->erpPost('Stock Entry', $stockEntryData);
            if (! Arr::has($stockEntryResponse, 'data')) {
                $err = Arr::get($stockEntryResponse, 'exception', 'An error occured while creating stock entry');
                $this->createFeedbackCompensate(
                    $productionOrderDetails->name,
                    $feedbackLogId,
                    $previousMesFeedbackQty,
                    $previousMesStatus,
                    $previousMesRemarks,
                    $jobTicketRows
                );
                throw new Exception($err);
            }

            $stockEntryData = $stockEntryResponse['data'];

            $filteredItem = collect($stockEntryData['items'])->filter(function ($item) use ($itemCode) {
                return $item['item_code'] == $itemCode;
            })->first();

            DB::connection('mysql_mes')->table('feedbacked_logs')->where('feedbacked_log_id', $feedbackLogId)->update(['ste_no' => $stockEntryData['name']]);

            $values = [
                'name' => uniqid(date('mdY')),
                'reference_type' => 'Stock Entry',
                'reference_name' => $filteredItem['name'],
                'reference_parent' => $filteredItem['parent'],
                'item_code' => $filteredItem['item_code'],
                'qty' => $filteredItem['qty'],
                'barcode' => $filteredItem['item_code'],
                'transaction_date' => $now->toDateTimeString(),
                'warehouse_user' => Auth::user()->wh_user,
                'issued_qty' => $filteredItem['qty'],
                'remarks' => data_get($stockEntryData, 'remarks'),
                'source_warehouse' => data_get($filteredItem, 's_warehouse'),
                'target_warehouse' => data_get($filteredItem, 't_warehouse'),
                'description' => $filteredItem['description'],
                'reference_no' => $stockEntryData['sales_order_no'] ?? $stockEntryData['material_request'],
                'creation' => $now->toDateTimeString(),
                'modified' => $now->toDateTimeString(),
                'modified_by' => Auth::user()->wh_user,
                'owner' => Auth::user()->wh_user,
                'uom' => $filteredItem['stock_uom'],
                'purpose' => 'Manufacture',
                'transaction_type' => 'Check In - Received',
            ];
            AthenaTransaction::query()->insert($values);

            return ApiResponse::success('Stock Entry has been created.');
        } catch (Exception $e) {
            Log::error('MainController feedProductionOrder failed', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return ApiResponse::failure($e->getMessage(), 500);
        }
    }

    /**
     * Revert MES and job_ticket when ERP (createFeedback) fails so we never leave "DB commits but storage fails".
     */
    private function createFeedbackCompensate(
        string $productionOrderName,
        int $feedbackLogId,
        $previousMesFeedbackQty,
        ?string $previousMesStatus,
        $previousMesRemarks,
        $jobTicketRows
    ): void {
        try {
            DB::connection('mysql_mes')->table('production_order')
                ->where('production_order', $productionOrderName)
                ->update([
                    'feedback_qty' => $previousMesFeedbackQty,
                    'status' => $previousMesStatus,
                    'remarks' => $previousMesRemarks,
                ]);
            DB::connection('mysql_mes')->table('feedbacked_logs')->where('feedbacked_log_id', $feedbackLogId)->delete();
            foreach ($jobTicketRows as $row) {
                DB::connection('mysql')->table('job_ticket')->where('job_ticket_id', $row->job_ticket_id)->update([
                    'completed_qty' => $row->completed_qty,
                    'status' => $row->status,
                    'remarks' => $row->remarks ?? null,
                    'last_modified_by' => Auth::user()->wh_user,
                ]);
            }
        } catch (Exception $e) {
            Log::error('MainController createFeedbackCompensate failed', [
                'production_order' => $productionOrderName,
                'feedbacked_log_id' => $feedbackLogId,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // /consignment_sales/{warehouse}
    public function consignmentSalesReport($warehouse, Request $request)
    {
        $monthNames = [null, 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        $monthNameShort = [null, 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sept', 'Oct', 'Nov', 'Dec'];
        $monthNow = (int) now()->format('m');
        $year = $request->year ? $request->year : now()->format('Y');
        $query = DB::table('tabConsignment Monthly Sales Report')
            ->where('status', '!=', 'Cancelled')
            ->where('fiscal_year', $year)
            ->where('warehouse', $warehouse)
            ->pluck('total_amount', 'month')
            ->toArray();

        $result = [];
        for ($i = 1; $i <= $monthNow; $i++) {
            $monthIndex = $monthNames[$i];
            $monthI = $monthNameShort[$i];
            $result[$monthI] = Arr::get($query, $monthIndex, 0);
        }

        return [
            'labels' => collect($result)->keys(),
            'data' => array_values($result),
        ];
    }

    public function purchaseRateHistory($itemCode)
    {
        $list = PurchaseOrder::query()
            ->from('tabPurchase Order as po')
            ->join('tabPurchase Order Item as poi', 'po.name', 'poi.parent')
            ->where('po.docstatus', 1)
            ->where('poi.item_code', $itemCode)
            ->select(
                'po.name',
                'po.transaction_date',
                'po.supplier',
                'po.supplier_name',
                'po.supplier_group',
                DB::raw('SUM(poi.qty) as po_qty'),
                DB::raw('MAX(poi.stock_uom) as stock_uom')
            )
            ->groupBy('po.name', 'po.transaction_date', 'po.supplier', 'po.supplier_name', 'po.supplier_group')
            ->orderBy('po.transaction_date', 'desc')
            ->orderBy('po.name', 'desc')
            ->paginate(10);

        $poNames = $list->getCollection()->pluck('name')->all();
        $receiptsByOrder = $this->purchaseReceiptsByOrder($itemCode, $poNames);
        $owners = [];
        foreach ($receiptsByOrder as $receipts) {
            foreach ($receipts as $receipt) {
                $owners[] = $receipt['owner'];
            }
        }
        $ownerNames = $this->purchaseReceiptOwnerNames($owners);

        $list->getCollection()->transform(function ($order) use ($receiptsByOrder, $ownerNames) {
            $receivedQty = 0.0;
            $rateAmount = 0.0;
            $valuationAmount = 0.0;
            $receiptRows = [];

            foreach ($receiptsByOrder[$order->name] ?? [] as $receipt) {
                $qty = (float) $receipt['qty'];
                $receivedQty += $qty;
                $rateAmount += (float) $receipt['rate_amount'];
                $valuationAmount += (float) $receipt['valuation_amount'];
                $receiptRows[] = [
                    'name' => $receipt['name'],
                    'qty' => $qty,
                    'stock_uom' => $receipt['stock_uom'] ?: $order->stock_uom,
                    'posting_date' => $receipt['posting_date'],
                    'received_by' => $this->formatPurchaseReceiptOwner($receipt['owner'], $ownerNames),
                    'purchase_rate' => $qty > 0 ? $receipt['rate_amount'] / $qty : null,
                    'valuation_rate' => $qty > 0 ? $receipt['valuation_amount'] / $qty : null,
                    'url' => $this->erpWebDocumentUrl('purchase-receipt', $receipt['name']),
                ];
            }

            $poQty = (float) $order->po_qty;
            $order->supplier_label = trim((string) ($order->supplier_name ?: $order->supplier));
            $order->supplier_group = trim((string) $order->supplier_group);
            $order->po_qty = $poQty;
            $order->stock_uom = trim((string) $order->stock_uom);
            $order->received_qty = $receivedQty;
            $order->received_percent = $poQty > 0 ? ($receivedQty / $poQty) * 100 : 0;
            $order->avg_purchase_rate = $receivedQty > 0 ? $rateAmount / $receivedQty : null;
            $order->avg_valuation_rate = $receivedQty > 0 ? $valuationAmount / $receivedQty : null;
            $order->status = $this->purchaseReceiptFulfillmentStatus($receivedQty, $poQty);
            $order->url = $this->erpWebDocumentUrl('purchase-order', $order->name);
            $order->receipts = $receiptRows;

            return $order;
        });

        $summary = $this->purchaseRateHistorySummary($itemCode);

        return view('tbl_item_purchase_history', compact('list', 'summary'));
    }

    /**
     * @param  array<int, string>  $poNames
     * @return array<string, array<string, array{name: string, posting_date: mixed, owner: mixed, qty: float, rate_amount: float, valuation_amount: float, stock_uom: mixed}>>
     */
    private function purchaseReceiptsByOrder(string $itemCode, array $poNames): array
    {
        if ($poNames === []) {
            return [];
        }

        $lines = $this->submittedPurchaseReceiptLines($itemCode)
            ->whereIn('pri.purchase_order', $poNames)
            ->select(
                'pr.name',
                'pr.posting_date',
                'pr.owner',
                'pri.purchase_order',
                'pri.qty',
                'pri.stock_uom',
                'pri.base_rate',
                'pri.valuation_rate'
            )
            ->orderBy('pr.posting_date', 'desc')
            ->orderBy('pr.name', 'desc')
            ->get();

        $grouped = [];
        foreach ($lines as $line) {
            $po = (string) $line->purchase_order;
            $name = (string) $line->name;
            if (! isset($grouped[$po][$name])) {
                $grouped[$po][$name] = [
                    'name' => $name,
                    'posting_date' => $line->posting_date,
                    'owner' => $line->owner,
                    'qty' => 0.0,
                    'rate_amount' => 0.0,
                    'valuation_amount' => 0.0,
                    'stock_uom' => $line->stock_uom,
                ];
            }

            $qty = (float) $line->qty;
            $rate = (float) $line->base_rate;
            $valuation = (float) $line->valuation_rate;
            if ($valuation <= 0) {
                $valuation = $rate;
            }

            $grouped[$po][$name]['qty'] += $qty;
            $grouped[$po][$name]['rate_amount'] += $qty * $rate;
            $grouped[$po][$name]['valuation_amount'] += $qty * $valuation;
            if (! $grouped[$po][$name]['stock_uom'] && $line->stock_uom) {
                $grouped[$po][$name]['stock_uom'] = $line->stock_uom;
            }
        }

        return $grouped;
    }

    /**
     * @return array{total_po_qty: float, total_received: float, received_percent: float, avg_purchase_rate: float|null, last_received_date: mixed, uom: string}
     */
    private function purchaseRateHistorySummary(string $itemCode): array
    {
        $orders = DB::table('tabPurchase Order as po')
            ->join('tabPurchase Order Item as poi', 'po.name', 'poi.parent')
            ->where('po.docstatus', 1)
            ->where('poi.item_code', $itemCode)
            ->selectRaw('COALESCE(SUM(poi.qty), 0) as total_po_qty, MAX(poi.stock_uom) as stock_uom')
            ->first();

        $receipts = $this->submittedPurchaseReceiptLines($itemCode)
            ->join('tabPurchase Order as po', function ($join) {
                $join->on('po.name', '=', 'pri.purchase_order')->where('po.docstatus', 1);
            })
            ->selectRaw('COALESCE(SUM(pri.qty), 0) as total_received, COALESCE(SUM(pri.qty * IFNULL(pri.base_rate, 0)), 0) as rate_amount, MAX(pr.posting_date) as last_received_date')
            ->first();

        $totalPoQty = (float) ($orders->total_po_qty ?? 0);
        $totalReceived = (float) ($receipts->total_received ?? 0);
        $rateAmount = (float) ($receipts->rate_amount ?? 0);

        return [
            'total_po_qty' => $totalPoQty,
            'total_received' => $totalReceived,
            'received_percent' => $totalPoQty > 0 ? ($totalReceived / $totalPoQty) * 100 : 0,
            'avg_purchase_rate' => $totalReceived > 0 ? $rateAmount / $totalReceived : null,
            'last_received_date' => $receipts->last_received_date ?? null,
            'uom' => trim((string) ($orders->stock_uom ?? '')),
        ];
    }

    private function submittedPurchaseReceiptLines(string $itemCode)
    {
        $query = DB::table('tabPurchase Receipt as pr')
            ->join('tabPurchase Receipt Item as pri', 'pr.name', 'pri.parent')
            ->where('pr.docstatus', 1)
            ->where('pri.item_code', $itemCode);

        if (Schema::hasColumn('tabPurchase Receipt', 'is_return')) {
            $query->where(function ($inner) {
                $inner->where('pr.is_return', 0)->orWhereNull('pr.is_return');
            });
        }

        return $query;
    }

    /**
     * @param  array<int, mixed>  $owners
     * @return array<string, string>
     */
    private function purchaseReceiptOwnerNames(array $owners): array
    {
        $owners = collect($owners)
            ->map(fn ($owner) => trim((string) $owner))
            ->filter()
            ->unique()
            ->values();

        if ($owners->isEmpty()) {
            return [];
        }

        $users = User::query()
            ->where(function ($query) use ($owners) {
                $query->whereIn('wh_user', $owners)
                    ->orWhereIn('frappe_userid', $owners)
                    ->orWhereIn('microsoft_email', $owners);
            })
            ->get(['wh_user', 'frappe_userid', 'microsoft_email', 'full_name']);

        $names = [];
        foreach ($users as $user) {
            $name = trim((string) $user->full_name);
            if ($name === '') {
                continue;
            }
            foreach (['wh_user', 'frappe_userid', 'microsoft_email'] as $field) {
                $key = strtolower(trim((string) $user->{$field}));
                if ($key !== '') {
                    $names[$key] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * @param  array<string, string>  $names
     */
    private function formatPurchaseReceiptOwner(?string $owner, array $names): string
    {
        $owner = trim((string) $owner);
        if ($owner === '') {
            return '';
        }

        $known = $names[strtolower($owner)] ?? '';
        if ($known !== '') {
            return $known;
        }

        $local = explode('@', $owner)[0];

        return ucwords(str_replace(['.', '_', '-'], ' ', $local));
    }

    private function purchaseReceiptFulfillmentStatus(float $receivedQty, float $poQty): string
    {
        if ($poQty > 0 && $receivedQty + 0.0001 >= $poQty) {
            return 'fully_received';
        }

        if ($receivedQty > 0) {
            return 'partially_received';
        }

        return 'not_received';
    }

    public function updateItemCost($itemCode, Request $request)
    {
        if ($request->price > 0) {
            Item::query()->where('name', $itemCode)->update(['custom_item_cost' => $request->price]);
        }

        $priceSettings = Singles::query()
            ->where('doctype', 'Price Settings')
            ->whereIn('field', ['minimum_price_computation', 'standard_price_computation', 'is_tax_included_in_rate'])
            ->pluck('value', 'field')
            ->toArray();

        $minimumPriceComputation = Arr::get($priceSettings, 'minimum_price_computation', 0);
        $standardPriceComputation = Arr::get($priceSettings, 'standard_price_computation', 0);
        $isTaxIncludedInRate = Arr::get($priceSettings, 'is_tax_included_in_rate', 0);

        $price = $request->price;

        $standardPrice = $price * $standardPriceComputation;
        $minPrice = $price * $minimumPriceComputation;
        if ($isTaxIncludedInRate) {
            $standardPrice = ($price * $standardPriceComputation) * 1.12;
        }

        $itemCost = '₱ '.number_format($price, 2, '.', ',');
        $standardPrice = '₱ '.number_format($standardPrice, 2, '.', ',');
        $minPrice = '₱ '.number_format($minPrice, 2, '.', ',');

        return [
            'item_cost' => $itemCost,
            'standard_price' => $standardPrice,
            'min_price' => $minPrice,
        ];
    }

    public function itemCostList(Request $request)
    {
        if (! in_array(Auth::user()->user_group, ['Manager', 'Director'])) {
            return redirect('/');
        }

        $itemGroups = ItemGroup::query()->where('parent_item_group', 'All Item Groups')->select('name', 'is_group')->get();

        return view('search_item_cost', compact('itemGroups'));
    }

    public function itemGroupPerParent($parent)
    {
        $itemGroups = ItemGroup::query()->where('parent_item_group', $parent)->selectRaw('name as id, name as text, is_group')->get()->toArray();

        return response()->json($itemGroups);
    }

    public function getParentItems(Request $request)
    {
        $itemGroup = $request->itemgroup;
        $itemGroupLevel1 = $request->itemgroup1;
        $itemGroupLevel2 = $request->itemgroup2;
        $itemGroupLevel3 = $request->itemgroup3;
        $itemGroupLevel4 = $request->itemgroup4;
        $itemGroupLevel5 = $request->itemgroup5;
        $variantOf = $request->variant_of;

        $templates = Item::query()
            ->where('has_variants', 1)
            ->enabled()
            ->stockItem()
            ->where('name', 'LIKE', '%'.$request->q.'%')
            ->when($itemGroup, function ($query) use ($itemGroup) {
                return $query->where('item_group', $itemGroup);
            })
            ->when($itemGroupLevel1, function ($query) use ($itemGroupLevel1) {
                return $query->where('item_group_level_1', $itemGroupLevel1);
            })
            ->when($itemGroupLevel2, function ($query) use ($itemGroupLevel2) {
                return $query->where('item_group_level_2', $itemGroupLevel2);
            })
            ->when($itemGroupLevel3, function ($query) use ($itemGroupLevel3) {
                return $query->where('item_group_level_3', $itemGroupLevel3);
            })
            ->when($itemGroupLevel4, function ($query) use ($itemGroupLevel4) {
                return $query->where('item_group_level_4', $itemGroupLevel4);
            })
            ->when($itemGroupLevel5, function ($query) use ($itemGroupLevel5) {
                return $query->where('item_group_level_5', $itemGroupLevel5);
            });

        if ($request->list) {
            $list = $templates
                ->when($variantOf, function ($query) use ($variantOf) {
                    return $query->where('name', $variantOf);
                })
                ->select('name', 'description')
                ->orderBy('name', 'asc')
                ->paginate(30);

            return view('tbl_item_templates', compact('list'));
        }

        $templateItems = $templates
            ->selectRaw('name as id, name as text')
            ->orderBy('name', 'asc')
            ->limit(20)
            ->get();

        return response()->json($templateItems);
    }

    public function itemVariants($variantOf)
    {
        if (! in_array(Auth::user()->user_group, ['Manager', 'Director'])) {
            return redirect('/');
        }

        $itemVariants = Item::query()
            ->leafVariants()
            ->enabled()
            ->stockItem()
            ->where('variant_of', $variantOf)
            ->select('name', 'custom_item_cost')
            ->get()
            ->toArray();

        $itemCodes = array_column($itemVariants, 'name');

        $attributesQuery = ItemVariantAttribute::query()->whereIn('parent', $itemCodes)->select('parent', 'attribute', 'attribute_value')->orderBy('idx', 'asc')->get();

        $attributeNames = collect($attributesQuery)->map(function (object $attribute) {
            return $attribute->attribute;
        })->unique();

        $attributes = [];
        foreach ($attributesQuery as $row) {
            $attributes[$row->parent][$row->attribute] = $row->attribute_value;
        }

        $userDepartment = Auth::user()->department;
        $allowedDepartment = DepartmentWithPriceAccess::query()->pluck('department')->toArray();

        $prices = [];

        $lastPurchaseOrder = PurchaseOrder::query()
            ->from('tabPurchase Order as po')
            ->join('tabPurchase Order Item as poi', 'po.name', 'poi.parent')
            ->where('po.docstatus', 1)
            ->whereIn('poi.item_code', $itemCodes)
            ->select('poi.base_rate', 'poi.item_code', 'po.supplier_group')
            ->orderBy('po.creation', 'desc')
            ->get();

        $lastLandedCostVoucher = LandedCostVoucher::query()
            ->from('tabLanded Cost Voucher as a')
            ->join('tabLanded Cost Item as b', 'a.name', 'b.parent')
            ->where('a.docstatus', 1)
            ->whereIn('b.item_code', $itemCodes)
            ->select('a.creation', 'b.item_code', 'b.rate', 'b.valuation_rate', DB::raw('ifnull(a.posting_date, a.creation) as transaction_date'), 'a.posting_date')
            ->orderBy('transaction_date', 'desc')
            ->get();

        $lastPurchaseOrderRates = collect($lastPurchaseOrder)->groupBy('item_code')->toArray();
        $lastLandedCostVoucherRates = collect($lastLandedCostVoucher)->groupBy('item_code')->toArray();

        $websitePrices = ItemPrice::query()
            ->where('price_list', 'Website Price List')
            ->where('selling', 1)
            ->whereIn('item_code', $itemCodes)
            ->orderBy('modified', 'desc')
            ->pluck('price_list_rate', 'item_code')
            ->toArray();

        $priceSettings = Singles::query()
            ->where('doctype', 'Price Settings')
            ->whereIn('field', ['minimum_price_computation', 'standard_price_computation', 'is_tax_included_in_rate'])
            ->pluck('value', 'field')
            ->toArray();

        $minimumPriceComputation = Arr::get($priceSettings, 'minimum_price_computation', 0);
        $standardPriceComputation = Arr::get($priceSettings, 'standard_price_computation', 0);
        $isTaxIncludedInRate = Arr::get($priceSettings, 'is_tax_included_in_rate', 0);

        foreach ($itemVariants as $row) {
            $rowName = is_array($row) ? ($row['name'] ?? '') : $row->name;
            $rate = 0;
            $standardPrice = 0;
            $minPrice = 0;
            if (Arr::has($lastPurchaseOrderRates, $rowName)) {
                $poItem = $lastPurchaseOrderRates[$rowName][0] ?? null;
                $supplierGroup = $poItem ? (is_array($poItem) ? ($poItem['supplier_group'] ?? null) : $poItem->supplier_group) : null;
                if ($supplierGroup == 'Imported') {
                    $lcItem = $lastLandedCostVoucherRates[$rowName][0] ?? null;
                    $rate = $lcItem ? (is_array($lcItem) ? ($lcItem['valuation_rate'] ?? 0) : $lcItem->valuation_rate) : 0;
                } else {
                    $rate = $poItem ? (is_array($poItem) ? ($poItem['base_rate'] ?? 0) : $poItem->base_rate) : 0;
                }
            }
            // custom item cost
            if ($rate <= 0) {
                $customCost = is_array($row) ? ($row['custom_item_cost'] ?? 0) : $row->custom_item_cost;
                $rate = $customCost ?: 0;
            }

            $dRate = ($rate * $standardPriceComputation);
            $minPrice = ($rate * $minimumPriceComputation);
            if ($isTaxIncludedInRate) {
                $dRate = ($rate * $standardPriceComputation) * 1.12;
            }

            $standardPrice = Arr::get($websitePrices, $rowName, $dRate);

            $prices[$rowName] = [
                'rate' => $rate,
                'standard' => $standardPrice,
                'minimum' => $minPrice,
            ];
        }

        $fixedStandardPrices = $this->fixedStandardSellingPrices($itemCodes);
        $canEditFixedPrice = Auth::user()->user_group === 'Director';

        return view('view_item_variants', compact('attributes', 'attributeNames', 'itemCodes', 'variantOf', 'prices', 'fixedStandardPrices', 'canEditFixedPrice'));
    }

    public function updateRate(Request $request)
    {
        DB::beginTransaction();
        try {
            $submittedCosts = $request->input('price', []);
            if (is_array($submittedCosts)) {
                foreach ($submittedCosts as $itemCode => $value) {
                    if ($value && $value > 0) {
                        Item::query()->where('name', $itemCode)->update(['custom_item_cost' => $value]);
                    }
                }
            }

            if (Auth::user()->user_group === 'Director') {
                $submittedFixedPrices = $request->input('fixed_price', []);
                if (is_array($submittedFixedPrices)) {
                    $this->syncFixedStandardSellingPrices($submittedFixedPrices);
                }
            }

            DB::commit();

            return redirect()->back()->with('success', 'Item prices has been updated.');
        } catch (Exception $e) {
            Log::error('MainController updateRate failed', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            DB::rollback();

            return redirect()->back()->with('error', 'There was a problem updating prices. Please try again.');
        }
    }

    /**
     * Latest selling rate on the Athena display price list, keyed by item code.
     *
     * @param  array<int, string>  $itemCodes
     * @return array<string, mixed>
     */
    private function fixedStandardSellingPrices(array $itemCodes): array
    {
        if ($itemCodes === []) {
            return [];
        }

        return ItemPrice::query()
            ->where('price_list', ItemPrice::ATHENA_DISPLAY_PRICE_LIST)
            ->where('selling', 1)
            ->whereIn('item_code', $itemCodes)
            ->orderBy('modified', 'desc')
            ->get(['item_code', 'price_list_rate'])
            ->unique('item_code')
            ->pluck('price_list_rate', 'item_code')
            ->all();
    }

    /**
     * Create or update Item Price rows for Fix Standard Selling Price.
     * Blank and zero values are ignored. Unchanged rates are left as they are.
     *
     * @param  array<string, mixed>  $submittedPrices
     */
    private function syncFixedStandardSellingPrices(array $submittedPrices): void
    {
        $rates = [];
        foreach ($submittedPrices as $itemCode => $value) {
            $itemCode = (string) $itemCode;
            if ($itemCode === '' || $value === null || $value === '' || ! is_numeric($value) || (float) $value <= 0) {
                continue;
            }
            $rates[$itemCode] = (float) $value;
        }

        if ($rates === []) {
            return;
        }

        $itemCodes = array_keys($rates);
        $existing = ItemPrice::query()
            ->where('price_list', ItemPrice::ATHENA_DISPLAY_PRICE_LIST)
            ->where('selling', 1)
            ->whereIn('item_code', $itemCodes)
            ->orderBy('modified', 'desc')
            ->get(['name', 'item_code', 'price_list_rate'])
            ->unique('item_code')
            ->keyBy('item_code');

        $stockUoms = Item::query()->whereIn('name', $itemCodes)->pluck('stock_uom', 'name');

        foreach ($rates as $itemCode => $rate) {
            $current = $existing->get($itemCode);
            if ($current && abs((float) $current->price_list_rate - $rate) < 0.00001) {
                continue;
            }

            if ($current) {
                $response = $this->erpPut('Item Price', $current->name, [
                    'price_list_rate' => $rate,
                ], true);
            } else {
                if (! $stockUoms->has($itemCode)) {
                    continue;
                }

                $payload = [
                    'item_code' => $itemCode,
                    'uom' => $stockUoms->get($itemCode),
                    'price_list' => ItemPrice::ATHENA_DISPLAY_PRICE_LIST,
                    'price_list_rate' => $rate,
                    'selling' => 1,
                ];

                $response = $this->erpPost('Item Price', $payload, true);
            }

            if (! empty($response['error']) || Arr::has($response, 'exception') || Arr::has($response, 'exc') || Arr::has($response, 'exc_type')) {
                $message = $response['message'] ?? 'Unable to save Fix Standard Selling Price.';
                if (! is_string($message) || $message === '') {
                    $message = 'Unable to save Fix Standard Selling Price.';
                }

                throw new Exception($message);
            }
        }
    }

    public function importFromEcommerce()
    {
        return view('import_from_ecommerce');
    }

    public function importImages(Request $request)
    {
        DB::beginTransaction();
        try {
            if ($request->hasFile('import_zip')) {
                $file = $request->file('import_zip');
                $ext = strtolower($file->getClientOriginalExtension());
                if ($ext !== 'zip') {
                    return redirect()->back()->with('error', 'Only .zip files are allowed.');
                }

                $maxZipBytes = 50 * 1024 * 1024; // 50 MB
                if ($file->getSize() > $maxZipBytes) {
                    return redirect()->back()->with('error', 'Zip file is too large. Maximum size is 50 MB.');
                }

                Storage::disk('upcloud')->makeDirectory('export/');

                $file->storeAs('export/', 'imported_athena_images.zip', 'upcloud');

                $now = now();
                $zip = new ZipArchive;
                if (Storage::disk('upcloud')->exists('export/imported_athena_images.zip') and $zip->open(storage_path('app/public/export/imported_athena_images.zip')) === true) {
                    $zip->extractTo(storage_path('app/public/export/'));
                    $zip->close();

                    Storage::disk('upcloud')->delete('export/imported_athena_images.zip');
                }

                $importedFiles = Storage::disk('upcloud')->files('export/');

                // Collect image files to save in DB (ignore path traversal or multi-segment paths)
                $collectImagesArr = collect($importedFiles)->map(function ($filePath) {
                    if (SafePath::pathContainsTraversal($filePath)) {
                        return null;
                    }
                    $parts = explode('/', $filePath);
                    $image = $parts[count($parts) - 1] ?? '';
                    if ($image === '' || str_contains($image, '..')) {
                        return null;
                    }

                    $exploded = explode('.', $image);
                    $imageName = Arr::get($exploded, 0);
                    $imageExtension = strtolower(Arr::get($exploded, 1, ''));

                    if (! in_array($imageExtension, ['webp', 'zip'])) {
                        return [
                            'item_code' => Arr::get(explode('-', $imageName), 1),
                            'image' => $image,
                        ];
                    }

                    return null;
                });

                $collectImagesArr = $collectImagesArr->filter(function ($value) {
                    return ! is_null($value);
                });

                $imagesArr = collect($collectImagesArr)->groupBy('item_code');
                $newImages = [];
                if ($imagesArr) {
                    $itemCodes = array_keys($imagesArr->toArray());

                    $collectAthenaImages = ItemImages::query()->whereIn('parent', $itemCodes)->get();
                    $athenaImages = collect($collectAthenaImages)->groupBy('parent');

                    foreach ($itemCodes as $itemCode) {
                        // Update order sequence of existing images (batch per item_code to avoid N+1)
                        if (Arr::has($athenaImages, $itemCode)) {
                            $newIdx = count(Arr::get($imagesArr, $itemCode, []));
                            $existing = $athenaImages[$itemCode];
                            $updates = [];
                            foreach ($existing as $i => $ath) {
                                /** @var object $ath */
                                $updates[$ath->name] = $newIdx + $i + 1;
                            }
                            if ($updates !== []) {
                                $conn = ItemImages::query()->getConnection();
                                $case = collect($updates)->map(fn ($idx, $name) => 'WHEN '.$conn->getPdo()->quote($name).' THEN '.(int) $idx)->implode(' ');
                                $names = array_keys($updates);
                                ItemImages::query()
                                    ->where('parent', $itemCode)
                                    ->whereIn('name', $names)
                                    ->update(['idx' => DB::raw("CASE name {$case} END")]);
                            }
                        }

                        // Save new images in DB
                        if (Arr::has($imagesArr, $itemCode)) {
                            foreach ($imagesArr[$itemCode] as $a => $image) {
                                if (empty($image['image']) || SafePath::pathContainsTraversal($image['image'])) {
                                    continue;
                                }
                                $a = $a + 1;
                                $imageName = $image['image'];
                                $imagePrefix = explode('-', $imageName)[0];
                                $jpg = $imagePrefix.$a.'-'.str_replace($imagePrefix.'-', '', $imageName);
                                $webp = explode('.', $jpg)[0].'.webp';

                                $newImages[] = [
                                    'name' => uniqid('', true),
                                    'creation' => $now->toDateTimeString(),
                                    'modified' => $now->toDateTimeString(),
                                    'modified_by' => Auth::user()->wh_user,
                                    'owner' => Auth::user()->wh_user,
                                    'idx' => $a,
                                    'from_ecommerce' => 1,
                                    'parent' => $image['item_code'],
                                    'parentfield' => 'item_images',
                                    'parenttype' => 'Item',
                                    'image_path' => $jpg,
                                ];

                                $srcPath = 'export/'.$image['image'];
                                $dstJpg = 'img/'.$jpg;
                                $dstWebp = 'img/'.$webp;
                                if (SafePath::pathUnderPrefix($srcPath, 'export') && Storage::disk('upcloud')->exists($srcPath) && ! SafePath::pathContainsTraversal($dstJpg) && ! Storage::disk('upcloud')->exists($dstJpg)) {
                                    Storage::disk('upcloud')->move($srcPath, $dstJpg);
                                }

                                $webpSrc = 'export/'.explode('.', $image['image'])[0].'.webp';
                                if (SafePath::pathUnderPrefix($webpSrc, 'export') && Storage::disk('upcloud')->exists($webpSrc) && ! SafePath::pathContainsTraversal($dstWebp) && ! Storage::disk('upcloud')->exists($dstWebp)) {
                                    Storage::disk('upcloud')->move($webpSrc, $dstWebp);
                                }
                            }
                        }
                    }
                }

                ItemImages::query()->insert($newImages);
                DB::commit();

                return redirect()->back()->with('success', 'E-Commerce Image(s) Imported');
            }

            return redirect()->back();
        } catch (Exception $e) {
            DB::rollback();

            if (Storage::disk('upcloud')->exists('export/')) {
                Storage::disk('upcloud')->deleteDirectory('export/');
            }

            return redirect()->back()->with('error', 'An error occured. Please try again later.');
        }
    }

    public function downloadImage($file)
    {
        $path = is_string($file) ? rawurldecode(trim($file)) : '';
        if ($path === '' || str_contains($path, '://')) {
            abort(404, 'File not found');
        }
        $allowedPrefixes = ['img', 'item-images', 'items'];
        if (SafePath::pathContainsTraversal($path) || ! collect($allowedPrefixes)->contains(fn ($prefix) => SafePath::pathUnderPrefix($path, $prefix))) {
            abort(404, 'File not found');
        }

        $disk = Storage::disk('upcloud');

        // Prefer original JPEG/PNG when requesting a WebP so the user gets a standard image file
        if (str_ends_with(strtolower($path), '.webp')) {
            $basePath = substr($path, 0, -5);
            foreach (['.jpg', '.jpeg', '.png'] as $ext) {
                $candidatePath = $basePath.$ext;
                if (SafePath::pathContainsTraversal($candidatePath)) {
                    continue;
                }
                if (collect($allowedPrefixes)->contains(fn ($prefix) => SafePath::pathUnderPrefix($candidatePath, $prefix)) && $disk->exists($candidatePath)) {
                    $contents = $disk->get($candidatePath);
                    $safeName = SafePath::sanitizeSegment(basename($basePath));
                    $downloadExt = in_array(strtolower($ext), ['.jpg', '.jpeg'], true) ? 'jpg' : 'png';
                    $mime = $downloadExt === 'jpg' ? 'image/jpeg' : 'image/png';

                    return Response::make($contents, 200, [
                        'Content-Type' => $mime,
                        'Content-Disposition' => 'attachment; filename="'.str_replace('"', '\\"', $safeName).'.'.$downloadExt.'"',
                    ]);
                }
            }
        }

        if (! $disk->exists($path)) {
            abort(404, 'File not found');
        }

        // Serve WebP as converted JPEG for download
        $contents = $disk->get($path);
        $image = @imagecreatefromstring($contents);
        if (! $image) {
            abort(500, 'WebP could not be converted to JPEG. The server may not support WebP, or the file may be invalid.');
        }
        ob_start();
        imagejpeg($image);
        $jpgData = ob_get_contents();
        ob_end_clean();
        imagedestroy($image);

        $safeName = SafePath::sanitizeSegment(basename(pathinfo($path, PATHINFO_FILENAME)));

        return Response::make($jpgData, 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'attachment; filename="'.str_replace('"', '\\"', $safeName).'.jpg"',
        ]);
    }

    public function getCustomers(Request $request)
    {
        $term = $request->term;
        $customers = Customer::where('name', 'like', "%$term%")->select('name')->get();

        return response()->json($customers);
    }

    public function getErpProjects(Request $request)
    {
        $term = $request->term;
        $projects = Project::where('name', 'like', "%$term%")->select('name')->get();

        return response()->json($projects);
    }

    public function getCustomerAddress(Request $request)
    {
        $term = $request->term;
        $customer = $request->customer;

        $customerDetails = DB::table('tabCustomer as c')
            ->join('tabDynamic Link as d', 'd.link_name', 'c.name')
            ->join('tabAddress as a', 'a.name', 'd.parent')
            ->where('d.link_doctype', 'Customer')
            ->where('d.parenttype', 'Address')
            ->when($customer, function ($query) use ($customer) {
                return $query->where('c.name', $customer);
            })
            ->where('a.name', 'LIKE', "%$term%")
            ->select('a.address_title', 'a.name', 'a.address_line1', 'a.address_line2', 'a.city')
            ->limit(10)
            ->get();

        $customerDetails = collect($customerDetails)->map(function (object $customer) {
            $customer->address_display = trim($customer->address_line1);
            if ($customer->address_line2) {
                $customer->address_display .= ", $customer->address_line2";
            }

            if ($customer->city) {
                $customer->address_display .= ", $customer->city";
            }

            return $customer;
        });

        return response()->json($customerDetails);
    }

    public function getBranchWarehouses(Request $request)
    {
        return $this->consignmentWarehouses($request);
    }

    public function getManuals()
    {
        $files = collect(Storage::disk('upcloud')->files('Manuals'))->map(function ($file) {
            return basename($file);
        });

        $consignmentPromodiserManuals = $files->filter(function ($file) {
            return str_contains($file, 'Consignment') && str_contains($file, 'Promodiser');
        });

        $consignmentSupervisorManuals = $files->filter(function ($file) {
            return str_contains($file, 'Consignment') && str_contains($file, 'Supervisors');
        });

        $genericManuals = $files->reject(function ($file) {
            return str_contains($file, 'Consignment');
        });

        return view('user_manual', compact('consignmentPromodiserManuals', 'consignmentSupervisorManuals', 'genericManuals'));
    }

    /**
     * Item Profile Actual On Hand: sum of sellable site-warehouse bin qty
     * (stock warehouses only; excludes consignment, assembly, reject).
     *
     * @param  array<int, string>  $itemCodes
     * @return array<string, float>
     */
    private function getSellableOnHandQtyByItem(array $itemCodes): array
    {
        if ($itemCodes === []) {
            return [];
        }

        $rows = DB::table('tabBin as b')
            ->join('tabWarehouse as w', 'w.name', '=', 'b.warehouse')
            ->whereIn('b.item_code', $itemCodes)
            ->where('w.stock_warehouse', 1)
            ->where('w.disabled', 0)
            ->where('w.is_group', 0)
            ->select('b.item_code', 'b.warehouse', 'b.actual_qty', 'w.parent_warehouse')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            if ($row->parent_warehouse == WarehouseConstants::P2_CONSIGNMENT_PARENT) {
                continue;
            }
            if (WarehouseConstants::isExcludedFromItemProfileStockSummary($row->parent_warehouse, $row->warehouse)) {
                continue;
            }
            $itemCode = $row->item_code;
            $map[$itemCode] = ($map[$itemCode] ?? 0) + (float) $row->actual_qty;
        }

        return $map;
    }

    private function erpWebDocumentUrl(?string $doctypeSlug, mixed $name): ?string
    {
        $base = rtrim((string) config('erp.web_base_url'), '/');
        $name = trim((string) $name);
        if ($base === '' || $doctypeSlug === null || $doctypeSlug === '' || $name === '') {
            return null;
        }

        return $base.'/app/'.$doctypeSlug.'/'.rawurlencode($name);
    }

    private function humanFileSize($bytes, $decimals = 2)
    {
        $size = ['B', 'KB', 'MB', 'GB', 'TB'];
        $factor = floor((strlen((string) $bytes) - 1) / 3);

        return sprintf("%.{$decimals}f", $bytes / pow(1024, $factor)).' '.$size[$factor];
    }

    public function uploadFiles(Request $request)
    {
        $now = now();
        $maxFileSizeBytes = 100 * 1024 * 1024; // 100 MB
        $allowedExtensions = SafePath::allowedDocumentExtensions();

        if ($request->hasFile('itemFile')) {
            $itemCode = SafePath::sanitizeSegment((string) $request->item_code);
            if ($itemCode === '') {
                return response()->json(['status' => false, 'message' => 'Invalid item code.'], 422);
            }

            $files = $request->file('itemFile');
            if (is_array($files)) {
                $files = array_values($files);
            } else {
                $files = $files ? [$files] : [];
            }

            $itemFiles = [];
            foreach ($files as $i => $file) {
                if (! $file->isValid()) {
                    if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                        return response()->json(['status' => false, 'message' => 'File too large. Maximum size is 100 MB.'], 422);
                    }

                    return response()->json(['status' => false, 'message' => 'File upload failed.'], 422);
                }
                if ($file->getSize() > $maxFileSizeBytes) {
                    return response()->json(['status' => false, 'message' => 'File too large. Maximum size is 100 MB.'], 422);
                }
                $originalExtension = strtolower($file->getClientOriginalExtension());
                if (! in_array($originalExtension, $allowedExtensions, true)) {
                    $allowedLabel = strtoupper(implode(', ', $allowedExtensions));

                    return response()->json([
                        'status' => false,
                        'message' => 'Invalid file format. Allowed types: '.$allowedLabel.'.',
                    ], 422);
                }

                $safeName = Str::random(40).'-'.$itemCode;
                $storedFilename = $safeName.'.'.$originalExtension;
                Storage::putFileAs('itemFiles/', $file, $storedFilename);

                $itemFiles[] = [
                    'name' => uniqid('', true),
                    'creation' => $now->toDateTimeString(),
                    'modified' => $now->toDateTimeString(),
                    'modified_by' => Auth::user()->wh_user,
                    'owner' => Auth::user()->wh_user,
                    'idx' => $i + 1,
                    'parent' => $request->item_code,
                    'parentfield' => 'item_files',
                    'parenttype' => 'Item',
                    'file_category' => $request->fileType,
                    'file_name' => SafePath::sanitizeSegment($file->getClientOriginalName()) ?: $storedFilename,
                    'file_path' => 'itemFiles/'.$storedFilename,
                    'file_size' => $this->humanFileSize($file->getSize()),
                ];
            }

            if ($itemFiles !== []) {
                DB::table('tabItem File')->insert($itemFiles);
            }

            return response()->json([
                'status' => true,
                'message' => 'File for '.$request->item_code.' has been uploaded.',
            ]);
        }

        return response()->json(['status' => false, 'message' => 'No file uploaded.'], 422);
    }

    public function getItemFiles($itemCode, $fileCategory = null)
    {
        $itemFiles = DB::table('tabItem File')
            ->where('parent', $itemCode)
            ->where('file_category', $fileCategory)
            ->orderBy('idx', 'asc')
            ->get();

        return view('tables.filesTable', ['item_files' => $itemFiles]);
    }

    /**
     * Serve an item file from the default disk, or from local public storage.
     */
    public function downloadFile(string $path)
    {
        if (SafePath::pathContainsTraversal($path)) {
            abort(404);
        }

        $inline = request()->boolean('inline');
        $downloadName = SafePath::sanitizeSegment(basename($path)) ?: 'file';
        $diskName = config('filesystems.default');

        if (SafePath::pathUnderPrefix($path, 'itemFiles') && Storage::disk($diskName)->exists($path)) {
            return Storage::disk($diskName)->response($path, $downloadName, [], $inline ? 'inline' : 'attachment');
        }

        $absolutePath = SafePath::resolveUnderRoot(storage_path('app/public'), $path);

        if ($absolutePath === null || ! is_file($absolutePath)) {
            abort(404);
        }

        return $inline
            ? response()->file($absolutePath)
            : response()->download($absolutePath);
    }

    public function deleteItemFile(Request $request)
    {
        $id = $request->file_id;
        $file = DB::table('tabItem File')->where('name', $id)->first();

        if ($file && $file->file_path) {
            if (SafePath::pathContainsTraversal($file->file_path) || ! SafePath::pathUnderPrefix($file->file_path, 'itemFiles')) {
                return response()->json(['status' => false, 'message' => 'Invalid file.'], 422);
            }
            foreach (array_unique([config('filesystems.default'), 'public']) as $diskName) {
                if (Storage::disk($diskName)->exists($file->file_path)) {
                    Storage::disk($diskName)->delete($file->file_path);
                }
            }
        }

        DB::table('tabItem File')->where('name', $id)->delete();

        return response()->json([
            'status' => true,
            'message' => 'File deleted successfully.',
        ]);
    }
}
