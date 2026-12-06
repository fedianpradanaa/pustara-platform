<?php

namespace App\Http\Controllers\Core\Transactions;

use App\Http\Controllers\Controller;
use App\Services\PurchaseOrderWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class BookMappingController extends Controller
{
    private function authorizeAdmin(Request $request): void
    {
        abort_unless((string) $request->user()->role === '0', 403);
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json([
            'clients' => DB::table('tclient')->where('flag_appr', 'Y')->orderBy('instansi_name')->get(['client_id', 'instansi_name']),
            'books' => DB::table('tbook as book')
                ->join('tcompany as supplier', 'book.supplier_id', '=', 'supplier.id')
                ->whereIn('supplier.type', ['1', '3'])
                ->where('book.is_available', true)->where('book.is_editing', false)
                ->orderBy('book.title')
                ->get(['book.book_id', 'book.title', 'book.sellprice', 'book.is_available', 'book.is_editing', 'supplier.name as supplier_name']),
            'orders' => DB::table('tpo_header as po')
                ->join('tclient as client', 'po.client_id', '=', 'client.client_id')
                ->whereIn('po.status', ['2', '3'])
                ->whereExists(function ($query) {
                    $query->selectRaw('1')
                        ->from('tmapping_book as mapping')
                        ->whereColumn('mapping.client_id', 'po.client_id')
                        ->whereColumn('mapping.po_number', 'po.po_number');
                })
                ->orderByDesc('po.po_date')
                ->get([
                    'po.client_id',
                    'client.instansi_name as client_name',
                    'po.po_number',
                    'po.po_date',
                    'po.po_type',
                    'po.persentase_supplier',
                    'po.status',
                ]),
        ]);
    }

    public function showOrder(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'client_id' => 'required|string',
            'po_number' => 'required|string',
            'po_date' => 'required|date',
        ]);

        $order = DB::table('tpo_header')
            ->where('client_id', $data['client_id'])
            ->where('po_number', $data['po_number'])
            ->where('po_date', $data['po_date'])
            ->whereIn('status', ['2', '3'])
            ->first();
        abort_unless($order, 404, 'PO tidak ditemukan atau tidak dapat diedit.');

        $books = DB::table('tpo_detail as detail')
            ->join('tbook as book', 'detail.book_id', '=', 'book.book_id')
            ->join('tcompany as supplier', 'book.supplier_id', '=', 'supplier.id')
            ->where('detail.client_id', $order->client_id)
            ->where('detail.po_number', $order->po_number)
            ->where('detail.po_date', $order->po_date)
            ->whereIn('supplier.type', ['1', '3'])
            ->orderBy('book.title')
            ->get([
                'book.book_id',
                'book.title',
                'book.sellprice',
                'detail.sellprice as order_sellprice',
                'detail.po_type as detail_type',
                'book.is_available',
                'book.is_editing',
                'supplier.name as supplier_name',
                'detail.qty',
            ]);

        $detailCount = DB::table('tpo_detail')->where('client_id', $order->client_id)
            ->where('po_number', $order->po_number)->where('po_date', $order->po_date)->count();
        abort_if($books->count() !== $detailCount, 409, 'Sebagian buku atau supplier PO tidak ditemukan. PO tidak dapat diedit.');

        $books->each(function ($book) use ($order) {
            $book->detail_type = $book->detail_type ?? $order->po_type;
        });

        return response()->json(['order' => $order, 'books' => $books]);
    }

    public function updateOrder(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'client_id' => 'required|string',
            'po_number' => 'required|string',
            'po_date' => 'required|date',
            'books' => 'required|array|min:1',
            'books.*.book_id' => 'required|string|distinct',
            'books.*.qty' => 'required|integer|min:1',
            'books.*.po_type' => ['nullable', Rule::in(['1', '2'])],
            'persentase_supplier' => 'nullable|numeric|gt:0|max:100',
        ]);

        $requiresApproval = DB::transaction(function () use ($data, $request) {
            $order = DB::table('tpo_header')
                ->where('client_id', $data['client_id'])
                ->where('po_number', $data['po_number'])
                ->where('po_date', $data['po_date'])
                ->lockForUpdate()
                ->first();
            abort_unless($order && in_array((string) $order->status, ['2', '3'], true), 409, 'PO tidak dapat diedit pada status saat ini.');

            $hasPayment = DB::table('tpo_paid_off')
                ->where('client_id', $order->client_id)
                ->where('po_number', $order->po_number)
                ->where('po_date', $order->po_date)
                ->where(function ($query) {
                    $query->where('status', '!=', '')
                        ->orWhere('payment_image', '!=', '');
                })
                ->exists();
            abort_if($hasPayment, 409, 'PO tidak dapat diedit karena supplier sudah mencatat pembayaran.');

            $currentDetails = DB::table('tpo_detail')
                ->where('client_id', $order->client_id)
                ->where('po_number', $order->po_number)
                ->where('po_date', $order->po_date)
                ->lockForUpdate()
                ->get()
                ->keyBy('book_id');
            $ids = collect($data['books'])->pluck('book_id')->sort()->values()->all();
            $books = DB::table('tbook')
                ->whereIn('book_id', $ids)
                ->orderBy('book_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('book_id');
            abort_unless($books->count() === count($ids), 409, 'Satu atau lebih buku tidak ditemukan.');
            $supplierIds = $books->pluck('supplier_id')->unique()->values();
            $supplierCount = DB::table('tcompany')
                ->whereIn('id', $supplierIds)
                ->whereIn('type', ['1', '3'])
                ->count();
            abort_unless($supplierCount === $supplierIds->count(), 409, 'Supplier buku tidak ditemukan.');
            abort_if($books->contains(function ($book) use ($currentDetails) {
                return (! $book->is_available || $book->is_editing) && ! $currentDetails->has($book->book_id);
            }), 409, 'Buku baru yang dipilih tidak tersedia untuk mapping.');
            $now = now();
            $email = $request->user()->email;
            $details = [];
            $mappings = [];
            $oldSales = $currentDetails->filter(fn ($detail) => (string) ($detail->po_type ?? $order->po_type) === '1');
            $newSales = [];
            foreach ($data['books'] as $item) {
                $book = $books[$item['book_id']];
                $oldDetail = $currentDetails->get($book->book_id);
                $type = (string) ($item['po_type'] ?? ($oldDetail->po_type ?? $order->po_type));
                $oldType = $oldDetail ? (string) ($oldDetail->po_type ?? $order->po_type) : null;
                if ($type === '1') {
                    $newSales[$book->book_id] = (int) $item['qty'];
                    abort_if($oldType !== '1' && (! $book->is_available || $book->is_editing), 409, 'Buku baru untuk penjualan tidak tersedia.');
                    abort_if($oldType !== '1' && (! is_numeric($book->sellprice) || $book->sellprice < 0), 409, 'Harga jual buku baru tidak valid.');
                }
                $details[] = [
                    'client_id' => $order->client_id,
                    'po_number' => $order->po_number,
                    'po_date' => $order->po_date,
                    'book_id' => $book->book_id,
                    'qty' => $item['qty'],
                    'sellprice' => $type === '2' ? 0 : ($oldType === '1' ? $oldDetail->sellprice : $book->sellprice),
                    'po_type' => $type,
                    'created_at' => $now->toDateTimeString(),
                    'created_by' => $email,
                ];
                $mappings[] = [
                    'client_id' => $order->client_id,
                    'po_number' => $order->po_number,
                    'book_id' => $book->book_id,
                    'copy' => $item['qty'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            $oldSalesQty = $oldSales->mapWithKeys(fn ($detail) => [$detail->book_id => (int) $detail->qty])->all();
            ksort($oldSalesQty);
            ksort($newSales);
            $salesChanged = $oldSalesQty !== $newSales;
            $percentage = $data['persentase_supplier'] ?? $order->persentase_supplier;
            abort_if(count($newSales) && (! is_numeric($percentage) || $percentage <= 0 || $percentage > 100), 422, 'Persentase supplier wajib diisi untuk buku penjualan.');
            $salesChanged = $salesChanged || (count($newSales) && (float) $percentage !== (float) $order->persentase_supplier);

            DB::table('tpo_paid_off')
                ->where('client_id', $order->client_id)
                ->where('po_number', $order->po_number)
                ->where('po_date', $order->po_date)
                ->delete();

            if ($salesChanged) {
                DB::table('tpo_revision')->insert([
                    'client_id' => $order->client_id,
                    'po_number' => $order->po_number,
                    'po_date' => $order->po_date,
                    'details' => json_encode($details, JSON_THROW_ON_ERROR),
                    'persentase_supplier' => $percentage ?: 0,
                    'created_at' => $now,
                    'created_by' => $email,
                ]);
                DB::table('tpo_header')->where('client_id', $order->client_id)
                    ->where('po_number', $order->po_number)->where('po_date', $order->po_date)
                    ->update(['status' => '1']);

                return true;
            }

            DB::table('tpo_detail')
                ->where('client_id', $order->client_id)
                ->where('po_number', $order->po_number)
                ->where('po_date', $order->po_date)
                ->delete();
            DB::table('tmapping_book')
                ->where('client_id', $order->client_id)
                ->where('po_number', $order->po_number)
                ->delete();
            DB::table('tpo_detail')->insert($details);
            DB::table('tmapping_book')->insert($mappings);

            DB::table('tpo_header')
                ->where('client_id', $order->client_id)
                ->where('po_number', $order->po_number)
                ->where('po_date', $order->po_date)
                ->update(['status' => '2']);

            return false;
        });

        return response()->json(['message' => $requiresApproval
            ? 'Revisi PO menunggu approval. Mapping lama tetap aktif sampai revisi disetujui.'
            : 'PO dan mapping buku berhasil diperbarui. Status PO kembali menunggu pengiriman ke supplier.']);
    }

    public function store(Request $request, PurchaseOrderWorkflow $workflow): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'client_id' => ['required', Rule::exists('tclient', 'client_id')->where('flag_appr', 'Y')],
            'po_type' => ['required', Rule::in(['1', '2'])],
            'po_number' => ['nullable', 'string', 'max:50'],
            'persentase_supplier' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            'books' => ['required', 'array', 'min:1'],
            'books.*.book_id' => ['required', 'string', 'distinct'],
            'books.*.qty' => ['required', 'integer', 'min:1'],
            'books.*.po_type' => ['nullable', Rule::in(['1', '2'])],
        ]);

        $order = DB::transaction(function () use ($data, $request, $workflow) {
            DB::table('tpo_number_lock')->where('id', 1)->lockForUpdate()->firstOrFail();
            $number = trim($data['po_number'] ?? '');
            if ($number === '') {
                $number = 'MAP-'.Str::uuid()->toString();
            }
            abort_if(DB::table('tpo_header')->where('po_number', $number)->exists(), 409, 'Nomor PO sudah digunakan. Pilih PO yang sudah ada untuk mengeditnya.');
            $client = DB::table('tclient')->where('client_id', $data['client_id'])->where('flag_appr', 'Y')->lockForUpdate()->first();
            abort_unless($client, 409, 'Client tidak lagi tersedia.');
            $ids = collect($data['books'])->pluck('book_id')->sort()->values()->all();
            $books = DB::table('tbook')->whereIn('book_id', $ids)->orderBy('book_id')->lockForUpdate()->get()->keyBy('book_id');
            abort_unless($books->count() === count($ids), 409, 'Satu atau lebih buku tidak ditemukan.');
            abort_if($books->contains(fn ($book) => ! $book->is_available || $book->is_editing), 409, 'Satu atau lebih buku tidak tersedia untuk mapping baru.');
            $supplierIds = $books->pluck('supplier_id')->unique()->values();
            $supplierCount = DB::table('tcompany')->whereIn('id', $supplierIds)->whereIn('type', ['1', '3'])->count();
            abort_unless($supplierCount === $supplierIds->count(), 409, 'Supplier buku tidak ditemukan.');

            $items = collect($data['books'])->map(function ($item) use ($data) {
                $item['po_type'] = (string) ($item['po_type'] ?? $data['po_type']);

                return $item;
            });
            $sales = $items->where('po_type', '1');
            abort_if($sales->isNotEmpty() && empty($data['persentase_supplier']), 422, 'Persentase supplier wajib diisi untuk buku penjualan.');
            abort_if($sales->contains(fn ($item) => ! is_numeric($books[$item['book_id']]->sellprice) || $books[$item['book_id']]->sellprice < 0), 409, 'Harga jual buku tidak valid.');
            $type = $sales->isNotEmpty() ? '1' : '2';
            $order = (object) [
                'client_id' => $client->client_id,
                'po_number' => $number,
                'po_date' => now('Asia/Jakarta')->toDateString(),
                'po_type' => $type,
            ];
            $email = $request->user()->email;
            DB::table('tpo_header')->insert([
                'client_id' => $order->client_id,
                'po_number' => $order->po_number,
                'po_date' => $order->po_date,
                'po_type' => $type,
                'po_amount' => 0,
                'po_discount' => 0,
                'persentase_supplier' => $type === '1' ? $data['persentase_supplier'] : 0,
                'distributor_id' => $client->company_id,
                'status' => '2',
                'created_at' => now(),
                'created_by' => $email,
            ]);
            foreach ($items as $item) {
                DB::table('tpo_detail')->insert([
                    'client_id' => $order->client_id,
                    'po_number' => $order->po_number,
                    'po_date' => $order->po_date,
                    'book_id' => $item['book_id'],
                    'qty' => $item['qty'],
                    'sellprice' => $item['po_type'] === '2' ? 0 : $books[$item['book_id']]->sellprice,
                    'po_type' => $item['po_type'],
                    'created_at' => now(),
                    'created_by' => $email,
                ]);
            }
            $workflow->mapBooks($order);

            return $order;
        });

        return response()->json(['message' => 'Mapping dan PO berhasil dibuat.', 'po_number' => $order->po_number], 201);
    }
}
