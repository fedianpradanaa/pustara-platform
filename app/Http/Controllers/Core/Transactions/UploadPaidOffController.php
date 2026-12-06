<?php

namespace App\Http\Controllers\Core\Transactions;

use Exception;
use File;
use Throwable;
use App\Logs;
use App\Http\Controllers\Controller;
use App\Http\Requests\Transaction\UploadPaidOffRequest;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Yajra\DataTables\Facades\DataTables;

class UploadPaidOffController extends Controller
{
    /**
     * Instantiate a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * Display a listing of the resource.
     *
     * @return JsonResponse
     * @throws Exception
     */
    public function index(Request $request): JsonResponse
    {
        $logs = new Logs(Arr::last(explode("\\", get_class())) . 'Log');
        $logs->write(__FUNCTION__, 'START');

        $results = [];
        try {
            DB::enableQueryLog();

            $tbook = DB::table('tbook as a')->sharedLock()
                ->select(
                    'a.*',
                    'b.name'
                )
                ->join('tcompany as b', function($join) {
					$join->on('a.supplier_id', '=', 'b.id')
                        ->whereIn('b.type', ['1', '3']);
				});

            $detail = DB::table('tpo_detail as a')->sharedLock()
                ->select(
                    'a.client_id as client_id',
                    'a.po_number as po_number',
                    'a.po_date as po_date',
                    'b.supplier_id as supplier_id',
                    'b.name as supplier_name',
                    'a.book_id as book_id',
                    'a.qty as qty',
                    'a.sellprice as sellprice',
                    'a.po_type as detail_type',
                    'c.status as status',
                    'c.payment_image as payment_image'
                )
                ->joinSub($tbook, 'b', function($join) {
                    $join->on('a.book_id', '=', 'b.book_id');
                })
                ->join('tpo_paid_off as c', function($join) {
					$join->on('a.client_id', '=', 'c.client_id')
                        ->on('b.supplier_id', '=', 'c.supplier_id')
                        ->on('a.po_number', '=', 'c.po_number')
                        ->on('a.po_date', '=', 'c.po_date');
				});

            $results = DB::table('tpo_header as a')->sharedLock()
                ->select(
                    'a.client_id as client_id',
                    'b.instansi_name as client_name',
                    'c.supplier_id as supplier_id',
                    'c.supplier_name as supplier_name',
                    'a.po_number as po_number',
                    'a.po_date as po_date',
                    DB::raw("CASE WHEN MAX(CASE WHEN COALESCE(c.detail_type, a.po_type) = '1' THEN 1 ELSE 0 END) = 1 THEN '1' ELSE '2' END as po_type"),
                    DB::raw('sum(c.sellprice * c.qty) as po_amount'),
                    'a.po_discount as po_discount',
                    'a.persentase_supplier as persentase_supplier',
                    DB::raw("CASE WHEN c.status != '' THEN c.status ELSE a.status END as status"),
                    'c.payment_image as payment_image'
                )
                ->join('tclient as b', function($join) {
					$join->on('a.client_id', '=', 'b.client_id');
				})
                ->joinSub($detail, 'c', function($join) {
					$join->on('a.client_id', '=', 'c.client_id')
                        ->on('a.po_number', '=', 'c.po_number')
                        ->on('a.po_date', '=', 'c.po_date');
				})
                ->groupBy(
                    'a.client_id',
                    'b.instansi_name',
                    'c.supplier_id',
                    'c.supplier_name',
                    'a.po_number',
                    'a.po_date',
                    'a.po_type',
                    'a.po_discount',
                    'a.persentase_supplier',
                    'a.status',
                    DB::raw("CASE WHEN c.status != '' THEN c.status ELSE a.status END"),
                    'c.payment_image'
                )
                ->get();

            $queries = DB::getQueryLog();
            for ($q = 0; $q < count($queries); $q++) {
                $sql = Str::replaceArray('?', $queries[$q]['bindings'], str_replace('?', "'?'", $queries[$q]['query']));
                $logs->write('BINDING', '[' . implode(', ', $queries[$q]['bindings']) . ']');
                $logs->write('SQL', $sql);
            }
        } catch (Throwable $th) {
            $logs->write("ERROR", $th->getMessage());
        }
        $logs->write(__FUNCTION__, "STOP\r\n");

        return DataTables::of($results)
            ->escapeColumns([])
            ->editColumn('po_amount', function ($value) {
                return number_format($value->po_amount, 0, 2) ?? 0;
            })
            ->addColumn('po_nett', function ($value) {
                $nett = ($value->persentase_supplier != 0) ? $value->po_amount * ($value->persentase_supplier / 100) : $value->po_amount;
                return number_format($nett, 0, ",", ".");
            })
            ->editColumn('payment_image', function ($value) {
                return file_exists(public_path($value->payment_image)) ? $value->payment_image : '';
            })
            ->addIndexColumn()
            ->toJson();
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  UploadPaidOffRequest  $request
     * @return JsonResponse
     */
    public function store(UploadPaidOffRequest $request): JsonResponse
    {
        abort_unless((string) $request->user()->role === '0', 403);
        $validated = $request->validated();
        $request->validate(['client_id' => 'required|string', 'supplier_id' => 'required|string', 'po_number' => 'required|string', 'po_date' => 'required|date']);
        $savedPath = null;
        try {
            DB::transaction(function () use ($validated, $request, &$savedPath) {
                $order = DB::table('tpo_header')->where('client_id', $validated['client_id'])
                    ->where('po_number', $validated['po_number'])->where('po_date', $validated['po_date'])->lockForUpdate()->first();
                abort_unless($order, 404, 'PO tidak ditemukan.');
                abort_unless((string) $order->status === '3', 409, 'PO belum dikirim ke supplier.');
                $hasSales = DB::table('tpo_detail as detail')->join('tbook as book', 'book.book_id', '=', 'detail.book_id')
                    ->where('detail.client_id', $order->client_id)->where('detail.po_number', $order->po_number)
                    ->where('detail.po_date', $order->po_date)->where('book.supplier_id', $validated['supplier_id'])
                    ->where(function ($query) use ($order) {
                        $query->where('detail.po_type', '1');
                        if ((string) $order->po_type === '1') {
                            $query->orWhereNull('detail.po_type');
                        }
                    })->exists();
                abort_unless($hasSales, 409, 'Supplier tidak memiliki buku penjualan pada PO ini.');
                $paid = DB::table('tpo_paid_off')->where('client_id', $order->client_id)
                    ->where('supplier_id', $validated['supplier_id'])->where('po_number', $order->po_number)
                    ->where('po_date', $order->po_date)->lockForUpdate()->first();
                abort_unless($paid, 409, 'Laporan supplier tidak ditemukan.');
                abort_if((string) $paid->status !== '' || (string) $paid->payment_image !== '', 409, 'Pembayaran supplier sudah tercatat.');
                $inv_folder = storage_path('app/public/images/invoice');
                if (!File::exists($inv_folder)) {
                    File::makeDirectory($inv_folder, 0777, true);
                }
                $extension = $request->file('file_images')->getClientOriginalExtension();
                $images_name = Str::uuid()->toString().'.'.$extension;
                $request->file('file_images')->move(public_path('/storage/images/invoice'), $images_name);
                $savedPath = public_path('/storage/images/invoice/'.$images_name);
                DB::table('tpo_paid_off')
                    ->where('client_id', $order->client_id)
                    ->where('supplier_id', $validated['supplier_id'])
                    ->where('po_number', $order->po_number)
                    ->where('po_date', $order->po_date)
                    ->update([
                        'status' => '4',
                        'payment_image' => '/storage/images/invoice/'.$images_name,
                    ]);
            });
        } catch (Throwable $exception) {
            if ($savedPath !== null && File::exists($savedPath) && !File::delete($savedPath)) {
                Log::error('Gagal menghapus bukti pembayaran setelah transaksi gagal.', ['path' => $savedPath]);
            }
            throw $exception;
        }

        return response()->json('Successfully upload bukti pembayaran.', 201);
    }

    /**
     * Display the specified resource.
     *
     * @return JsonResponse
     * @throws Exception
     */
    public function show(string $id): JsonResponse
    {
        $logs = new Logs(Arr::last(explode("\\", get_class())) . 'Log');

        if (request()->has('param') && request()->param != '') {
            switch (request()->param) {
                case 'detail-po':
                    DB::enableQueryLog();

                    $supplier = request()->supplier ?? '';
                    $ponumber = request()->ponumber ?? '';
                    $podate = request()->podate ?? '';
                    $client = request()->client ?? '';

                    $tbook = DB::table('tbook as a')->sharedLock()
                        ->select(
                            'a.*',
                            'b.name',
                            'c.description as publisher_desc'
                        )
                        ->join('tcompany as b', function($join) {
                            $join->on('a.supplier_id', '=', 'b.id')
                                ->whereIn('b.type', ['1', '3']);
                        })
                        ->leftJoin('tpublisher as c', function($join) {
                            $join->on('a.supplier_id', '=', 'c.client_id') 
                                ->on('a.publisher_id', '=', 'c.id');
                        });

                    $detail = DB::table('tpo_header as a')->sharedLock()
                        ->select(
                            'a.client_id as client_id',
                            'a.po_number as po_number',
                            'a.po_date as po_date',
                            'c.supplier_id as supplier_id',
                            'c.name as supplier_name',
                            'b.book_id as book_id',
                            'c.title as book_name',
                            'b.qty as qty',
                            'b.sellprice as sellprice',
                            'c.cover as cover',
                            'c.isbn as isbn',
                            'c.writer as writer',
                            'c.publisher_id as publisher_id',
                            'c.publisher_desc as publisher_desc',
                            'a.persentase_supplier as persentase_supplier'
                        )
                        ->join('tpo_detail as b', function($join) {
                            $join->on('a.client_id', '=', 'b.client_id')
                                ->on('a.po_number', '=', 'b.po_number')
                                ->on('a.po_date', '=', 'b.po_date');
                        })
                        ->joinSub($tbook, 'c', function($join) {
                            $join->on('b.book_id', '=', 'c.book_id');
                        })
                        ->when(isset($supplier) && $supplier != '', function($query) use ($supplier) {
                            $query->where('c.supplier_id', $supplier);
                        })
                        ->when(isset($ponumber) && $ponumber != '', function($query) use ($ponumber) {
                            $query->where('a.po_number', $ponumber);
                        })
                        ->when(isset($podate) && $podate != '', function($query) use ($podate) {
                            $query->where('a.po_date', $podate);
                        })
                        ->when(isset($client) && $client != '', function($query) use ($client) {
                            $query->where('a.client_id', $client);
                        })
                        ->get();

                    $queries = DB::getQueryLog();
                    for ($q = 0; $q < count($queries); $q++) {
                        $sql = Str::replaceArray('?', $queries[$q]['bindings'], str_replace('?', "'?'", $queries[$q]['query']));
                        $logs->write('BINDING', '[' . implode(', ', $queries[$q]['bindings']) . ']');
                        $logs->write('SQL', $sql);
                    }

                    $results = [];
                    if ($detail) {
                        $results = $detail->map(function($value, $key) {
                            $total_gross = $value->sellprice * $value->qty;
                            $total_nett = ($value->persentase_supplier != 0) ? ($value->sellprice * $value->qty) * ($value->persentase_supplier / 100) : ($value->sellprice * $value->qty);
                            $nett = ($value->persentase_supplier != 0) ? $value->sellprice * ($value->persentase_supplier / 100) : $value->sellprice;

                            return [
                                'cover' => file_exists(public_path('storage/covers/' . $value->cover)) ? 'storage/covers/' . $value->cover : '',
                                'client_id' => $value->client_id,
                                'po_number' => $value->po_number,
                                'po_date' => $value->po_date,
                                'supplier_id' => $value->supplier_id,
                                'supplier_name' => $value->supplier_name,
                                'book_id' => $value->book_id,
                                'book_name' => $value->book_name,
                                'qty' => $value->qty,
                                'sellprice' => number_format($value->sellprice, 0, 2),
                                'isbn' => $value->isbn,
                                'writer' => $value->writer,
                                'publisher_id' => $value->publisher_id,
                                'publisher_desc' => $value->publisher_desc,
                                'nett' => number_format($nett, 0, 2),
                                'total_gross' => number_format($total_gross, 0, 2),
                                'total_nett' => number_format($total_nett, 0, 2),
                            ];
                        });
                    }

                    return response()->json($results, 200);
                break;

                default:
                    return response()->json(request()->param, 200);
                break;
            }
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
}
