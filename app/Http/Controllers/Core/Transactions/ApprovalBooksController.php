<?php

namespace App\Http\Controllers\Core\Transactions;

use Exception;
use File;
use Throwable;
use App\Logs;
use App\Http\Controllers\Controller;
use App\Http\Requests\Transaction\ApprovalBooksUpdateRequest;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Yajra\DataTables\Facades\DataTables;

class ApprovalBooksController extends Controller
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

        $status = $request->status;

        $results = [];
        try {
            DB::enableQueryLog();

            $results = DB::table('tbook_draft as a')->sharedLock()
                ->select(
                    'a.supplier_id as supplier_id',
                    'a.book_id as book_id', 
                    'a.isbn as isbn', 
                    'a.eisbn as eisbn', 
                    'a.title as title', 
                    'a.writer as writer', 
                    'a.publisher_id as publisher_id',
                    'c.description as publisher_desc',
                    'a.size as size', 
                    'a.year as year', 
                    'a.volume as volume', 
                    'a.edition as edition', 
                    'a.page as page', 
                    'a.sinopsis as sinopsis', 
                    'a.sellprice as sellprice', 
                    'a.rentprice as rentprice', 
                    'a.retailprice as retailprice', 
                    'a.city as city', 
                    'a.category_id as category_id', 
                    'b.category_desc as category_desc',
                    'a.book_format_id as book_format_id', 
                    'a.filename as filename', 
                    'a.cover as cover', 
                    'a.age as age', 
                    'a.status as status', 
                    'a.reason as reason', 
                    'a.createdate as createdate',
                )
                ->leftJoin('tcompany_category as b', function($join) {
					$join->on('a.supplier_id', '=', 'b.client_id') 
						->on('a.category_id', '=', 'b.category_id') ;
				})
                ->leftJoin('tpublisher as c', function($join) {
					$join->on('a.supplier_id', '=', 'c.client_id') 
						->on('a.publisher_id', '=', 'c.id') ;
				})
                ->whereIn('a.supplier_id', $request->param)
                ->when(isset($status) && count($status) > 0, function($query) use ($status) {
                    $query->whereIn('a.status', $status);
                })
                ->whereNotIn('a.status', [1])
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
            ->editColumn('book_id', function ($value) {
                return $value->book_id ?? '';
            })
            ->editColumn('isbn', function ($value) {
                return $value->isbn ?? '';
            })
            ->editColumn('eisbn', function ($value) {
                return $value->eisbn ?? '';
            })
            ->editColumn('title', function ($value) {
                return $value->title ?? '';
            })
            ->editColumn('writer', function ($value) {
                return $value->writer ?? '';
            })
            ->editColumn('publisher_id', function ($value) {
                return $value->publisher_id ?? '';
            })
            ->editColumn('publisher_desc', function ($value) {
                return $value->publisher_desc ?? '';
            })
            ->editColumn('size', function ($value) {
                return $value->size ?? '';
            })
            ->editColumn('year', function ($value) {
                return $value->year ?? '';
            })
            ->editColumn('volume', function ($value) {
                return $value->volume ?? '';
            })
            ->editColumn('edition', function ($value) {
                return $value->edition ?? '';
            })
            ->editColumn('page', function ($value) {
                return $value->page ?? '';
            })
            ->editColumn('sinopsis', function ($value) {
                return $value->sinopsis ?? '';
            })
            ->editColumn('sellprice', function ($value) {
                return $value->sellprice ?? '';
            })
            ->editColumn('rentprice', function ($value) {
                return $value->rentprice ?? '';
            })
            ->editColumn('retailprice', function ($value) {
                return $value->retailprice ?? '';
            })
            ->editColumn('city', function ($value) {
                return $value->city ?? '';
            })
            ->editColumn('category_id', function ($value) {
                return $value->category_id ?? '';
            })
            ->editColumn('category_desc', function ($value) {
                return $value->category_desc ?? '';
            })
            ->editColumn('book_format_id', function ($value) {
                return $value->book_format_id ?? '';
            })
            ->editColumn('filename', function ($value) {
                return $value->filename ?? '';
            })
            ->editColumn('cover', function ($value) {
                return $value->cover ?? '';
            })
            ->editColumn('age', function ($value) {
                return $value->age ?? '';
            })
            ->editColumn('status', function ($value) {
                return $value->status ?? '';
            })
            ->editColumn('reason', function ($value) {
                return $value->reason ?? '';
            })
            ->editColumn('createdate', function ($value) {
                return Carbon::parse($value->createdate)->toDateTimeString();
            })
            ->addColumn('path_cover', function ($value) {
                if (!$value->cover) {
                    return '';
                }

                $locations = $value->status != '1' && $value->status != '2' && $value->status != '5'
                    ? ['published', 'temporary', 'draft']
                    : ['temporary', 'draft', 'published'];
                $disk = Storage::disk('public');

                foreach ($locations as $location) {
                    $coverPath = ['published' => 'covers/', 'temporary' => 'tmp/covers_tmp/', 'draft' => 'covers_draft/'][$location].$value->cover;

                    if ($disk->exists($coverPath)) {
                        return route('encrypt-books-cover', ['location' => $location, 'filename' => $value->cover]);
                    }
                }

                return '';
            })
            ->addColumn('select', function ($value) {
                return $value->book_id .'|'. $value->status;
            })
            ->addColumn('file_size', function ($value) {
                $paths = $value->status != '1' && $value->status != '2' && $value->status != '5'
                    ? ['books/', 'tmp/books_tmp/', 'books_draft/']
                    : ['tmp/books_tmp/', 'books_draft/', 'books/'];
                foreach ($paths as $path) {
                    if (Storage::exists($path.$value->filename)) {
                        return number_format(Storage::size($path.$value->filename) / 1048576, 2).' MB';
                    }
                }

                return '0 MB';
            })
            ->addIndexColumn()
            ->toJson();
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function store(Request $request): JsonResponse
    {
        abort_unless((int) $request->user()->role === 0, 403);
        $logs = new Logs(Arr::last(explode("\\", get_class())) . 'Log');
        $logs->write(__FUNCTION__, 'START');

        $result['status'] = 200;
        $result['message'] = '';
        $approve = false;
        try {
            DB::enableQueryLog();

            foreach (request()->request->all() as $key => $value) {
                $movedFiles = [];
                try {
                    $approve = DB::transaction(function () use ($value, &$movedFiles) {
                        DB::table('tbook')->where('book_id', $value)->lockForUpdate()->first();
                        $draft = DB::table('tbook_draft as a')
                            ->select(
                                'a.book_id as book_id',
                                'a.supplier_id as supplier_id',
                                'a.isbn as isbn',
                                'a.eisbn as eisbn',
                                'a.title as title',
                                'a.writer as writer',
                                'a.publisher_id as publisher_id',
                                'a.size as size',
                                'a.year as year',
                                'a.volume as volume',
                                'a.edition as edition',
                                'a.page as page',
                                'a.sinopsis as sinopsis',
                                'a.sellprice as sellprice',
                                'a.rentprice as rentprice',
                                'a.retailprice as retailprice',
                                'a.city as city',
                                'a.category_id as category_id',
                                'a.book_format_id as book_format_id',
                                'a.filename as filename',
                                'a.cover as cover',
                                'a.age as age',
                                'a.status as status'
                            )
                            ->where('book_id', $value)
                            ->lockForUpdate()
                            ->first();

                        if (!$draft) {
                            throw new \RuntimeException('Book '.$value.' was not found.');
                        }
                        if ((string) $draft->status !== '2') {
                            throw new \RuntimeException('Book '.$value.' is not awaiting approval.');
                        }

                        if (!$draft->filename || !$draft->cover) {
                            throw new \RuntimeException('Book '.$value.' is missing its file or cover name.');
                        }

                        $files = [
                            [
                                'disk' => 'local',
                                'source' => Storage::disk('local')->exists('tmp/books_tmp/'.$draft->filename)
                                    ? 'tmp/books_tmp/'.$draft->filename : 'books_draft/'.$draft->filename,
                                'destination' => 'books/'.$draft->filename,
                                'label' => 'book file',
                                'name' => $draft->filename,
                            ],
                            [
                                'disk' => 'public',
                                'source' => Storage::disk('public')->exists('tmp/covers_tmp/'.$draft->cover)
                                    ? 'tmp/covers_tmp/'.$draft->cover : 'covers_draft/'.$draft->cover,
                                'destination' => 'covers/'.$draft->cover,
                                'label' => 'book cover',
                                'name' => $draft->cover,
                            ],
                        ];

                        foreach ($files as $file) {
                            $disk = Storage::disk($file['disk']);

                            if ($disk->exists($file['source'])) {
                                if (!$disk->move($file['source'], $file['destination'])) {
                                    throw new \RuntimeException('Failed to move '.$file['label'].' '.$file['name'].'.');
                                }

                                $movedFiles[] = $file;
                            } elseif (!$disk->exists($file['destination'])) {
                                throw new \RuntimeException(
                                    'The '.$file['label'].' for book '.$draft->book_id.' was not found.'
                                );
                            }
                        }

                        DB::table('tbook')->updateOrInsert([
                            'book_id' => $draft->book_id,
                        ], [
                            'supplier_id' => $draft->supplier_id,
                            'isbn' => $draft->isbn,
                            'eisbn' => $draft->eisbn,
                            'title' => $draft->title,
                            'writer' => $draft->writer,
                            'publisher_id' => $draft->publisher_id,
                            'size' => $draft->size,
                            'year' => $draft->year,
                            'volume' => $draft->volume,
                            'edition' => $draft->edition,
                            'page' => $draft->page,
                            'sinopsis' => $draft->sinopsis,
                            'sellprice' => $draft->sellprice,
                            'rentprice' => $draft->rentprice,
                            'retailprice' => $draft->retailprice,
                            'city' => $draft->city,
                            'category_id' => $draft->category_id,
                            'book_format_id' => $draft->book_format_id,
                            'filename' => $draft->filename,
                            'cover' => $draft->cover,
                            'age' => $draft->age,
                            'is_editing' => false,
                            'createdate' => Carbon::now('Asia/Jakarta'),
                            'createby' => auth()->user()->email,
                            'updatedate' => Carbon::now('Asia/Jakarta'),
                            'updateby' => auth()->user()->email,
                        ]);

                        return DB::table('tbook_draft')
                            ->where('book_id', $value)
                            ->update([
                                'status' => '3',
                                'updatedate' => Carbon::now('Asia/Jakarta'),
                                'updateby' => auth()->user()->email
                            ]) > 0;
                    });
                } catch (Throwable $th) {
                    foreach (array_reverse($movedFiles) as $file) {
                        $disk = Storage::disk($file['disk']);
                        if ($disk->exists($file['destination']) && !$disk->move($file['destination'], $file['source'])) {
                            $logs->write('ERROR', 'Failed to restore '.$file['label'].' after approval failed.');
                        }
                    }

                    throw $th;
                }
            }
            
            if ($approve) {
                $logs->write("INFO", "Successfully approve");

                $result['status'] = 201;
                $result['message'] = "Successfully approve.";
            }

            $queries = DB::getQueryLog();
            for ($q = 0; $q < count($queries); $q++) {
                $logs->write('BINDING', '[' . implode(', ', $queries[$q]['bindings']) . ']');
                $logs->write('SQL', $queries[$q]['query']);
            }
        } catch (Throwable $th) {
            $logs->write("ERROR", $th->getMessage());

            $result['status'] = 500;
            $result['message'] = "Failed approve.<br>" . $th->getMessage();
        }

        return response()->json($result['message'], $result['status']);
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
                case 'supplier-mst':
                    DB::enableQueryLog();

                    $supplier = DB::table('users as a')->sharedLock()
                        ->select(
                            'a.client_id as id',
                            'b.name as name'
                        )
                        ->join('tcompany as b', function($join) {
							$join->on('a.client_id', '=', 'b.id') ;
						})
                        ->whereNotNull('email_verified_at')
                        ->get();

                    $queries = DB::getQueryLog();
                    for ($q = 0; $q < count($queries); $q++) {
                        $sql = Str::replaceArray('?', $queries[$q]['bindings'], str_replace('?', "'?'", $queries[$q]['query']));
                        $logs->write('BINDING', '[' . implode(', ', $queries[$q]['bindings']) . ']');
                        $logs->write('SQL', $sql);
                    }

                    $results = [];
                    if($supplier) {
                        $results = $supplier->map(function($value, $key) {
                            return [
                                'id' => $value->id,
                                'name' => $value->name
                            ];
                        });
                    }

                    return response()->json($results, 200);
                break;

                case 'category-mst':
                    DB::enableQueryLog();

                    $client_id = request()->client ?? '';
                    $ketegori = DB::table('tcompany_category as a')->sharedLock()
                        ->select(
                            'a.category_id as id',
                            'a.category_desc as name'
                        )
                        ->where('client_id', $client_id)
                        ->get();

                    $queries = DB::getQueryLog();
                    for ($q = 0; $q < count($queries); $q++) {
                        $sql = Str::replaceArray('?', $queries[$q]['bindings'], str_replace('?', "'?'", $queries[$q]['query']));
                        $logs->write('BINDING', '[' . implode(', ', $queries[$q]['bindings']) . ']');
                        $logs->write('SQL', $sql);
                    }

                    $results = [];
                    if($ketegori) {
                        $results = $ketegori->map(function($value, $key) {
                            return [
                                'id' => $value->id,
                                'name' => $value->name
                            ];
                        });
                    }

                    return response()->json($results, 200);
                break;

                case 'publisher-mst':
                    DB::enableQueryLog();

                    $client_id = request()->client ?? '';
                    $publisher = DB::table('tpublisher as a')->sharedLock()
                        ->select(
                            'a.id as id',
                            'a.description as name'
                        )
                        ->where('client_id', $client_id)
                        ->get();

                    $queries = DB::getQueryLog();
                    for ($q = 0; $q < count($queries); $q++) {
                        $sql = Str::replaceArray('?', $queries[$q]['bindings'], str_replace('?', "'?'", $queries[$q]['query']));
                        $logs->write('BINDING', '[' . implode(', ', $queries[$q]['bindings']) . ']');
                        $logs->write('SQL', $sql);
                    }

                    $results = [];
                    if($publisher) {
                        $results = $publisher->map(function($value, $key) {
                            return [
                                'id' => $value->id,
                                'name' => $value->name
                            ];
                        });
                    }

                    return response()->json($results, 200);
                break;
            }
        }
    }

    /**
     * Update the specified resource in storage.
     *
     * @param ApprovalBooksUpdateRequest $request
     * @param string $id
     * @return JsonResponse
     */
    public function update(ApprovalBooksUpdateRequest $request, string $id): JsonResponse
    {
        abort_unless((int) $request->user()->role === 0, 403);
        abort_unless($id === $request->book_id, 404);
        $request->validate([
            'cover_file' => ['nullable', 'image', 'mimes:jpg,jpeg', 'max:10240'],
        ], [], [
            'cover_file' => 'Cover Buku',
        ]);
        $coverFile = $request->file('cover_file');
        
        $logs = new Logs(Arr::last(explode("\\", get_class())) . 'Log');
        $logs->write(__FUNCTION__, 'START');

        $result['status'] = 200;
        $result['message'] = '';
        $newCover = null;
        $oldCover = null;
        $committed = false;
        try {
            DB::enableQueryLog();

            $update = DB::transaction(function () use ($request, $coverFile, &$newCover, &$oldCover) {
                $draft = DB::table('tbook_draft')
                    ->where('book_id', $request->book_id)
                    ->lockForUpdate()
                    ->first();

                if (!$draft || (string) $draft->status !== '2') {
                    return false;
                }

                $updates = [
                    'isbn' => $request->isbn,
                    'eisbn' => $request->eisbn,
                    'title' => $request->title,
                    'writer' => $request->writer,
                    'publisher_id' => $request->publisher_id,
                    'size' => $request->size,
                    'year' => $request->year,
                    'volume' => $request->volume,
                    'edition' => $request->edition,
                    'page' => $request->page,
                    'sinopsis' => $request->sinopsis,
                    'sellprice' => $request->sellprice,
                    'rentprice' => $request->rentprice,
                    'retailprice' => $request->retailprice,
                    'city' => $request->city,
                    'category_id' => $request->category_id,
                    'age' => $request->age,
                    'updatedate' => Carbon::now('Asia/Jakarta'),
                    'updateby' => auth()->user()->email
                ];

                if ($coverFile) {
                    $newCover = Str::uuid()->toString().'.jpg';
                    if (!Storage::disk('public')->putFileAs('covers_draft', $coverFile, $newCover)) {
                        throw new \RuntimeException('Failed to store the replacement cover.');
                    }

                    $oldCover = $draft->cover;
                    $updates['cover'] = $newCover;
                }

                DB::table('tbook_draft')
                    ->where('book_id', $request->book_id)
                    ->where('status', '2')
                    ->update($updates);

                return true;
            });
            $committed = (bool) $update;
            
            if ($update) {
                if ($oldCover && !DB::table('tbook_draft')->where('cover', $oldCover)->exists()) {
                    foreach (['tmp/covers_tmp/', 'covers_draft/'] as $directory) {
                        $oldPath = $directory.$oldCover;
                        if (Storage::disk('public')->exists($oldPath) && !Storage::disk('public')->delete($oldPath)) {
                            $logs->write('ERROR', 'Failed to remove replaced cover '.$oldPath);
                        }
                    }
                }

                $logs->write("INFO", "Successfully Update");

                $result['status'] = 201;
                $result['message'] = "Successfully Update.";
            } else {
                $result['status'] = 409;
                $result['message'] = "Buku tidak lagi berstatus review.";
            }

            $queries = DB::getQueryLog();
            for ($q = 0; $q < count($queries); $q++) {
                $logs->write('BINDING', '[' . implode(', ', $queries[$q]['bindings']) . ']');
                $logs->write('SQL', $queries[$q]['query']);
            }
        } catch (Throwable $th) {
            if (!$committed && $newCover && Storage::disk('public')->exists('covers_draft/'.$newCover)
                && !Storage::disk('public')->delete('covers_draft/'.$newCover)) {
                $logs->write('ERROR', 'Failed to remove unreferenced replacement cover '.$newCover);
            }

            $logs->write("ERROR", $th->getMessage());

            $result['status'] = 500;
            $result['message'] = "Failed Update.<br>" . $th->getMessage();
        }

        return response()->json($result['message'], $result['status']);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  string  $id
     * @return JsonResponse
     */
    public function destroy(string $id): JsonResponse
    {
        return response()->json(['id' => $id], 200);
    }

    /**
     * @param Request $request
     * @return BinaryFileResponse
     */
    public function downloadFile(Request $request)
    {
        if (Storage::exists('books/'. str_replace('&amp;', '&', $request->file))) {
            $filePath = 'books/'.$request->file;
            $fileContent = Storage::get($filePath);
        } elseif (Storage::exists('books_draft/'.$request->file)) {
            $filePath = 'books_draft/'.$request->file;
            $fileContent = Storage::get($filePath);
        } else {
            $filePath = 'tmp/books_tmp/'.$request->file;
            $fileContent = Storage::get($filePath);
        }

        return response()->make($fileContent, 200, [
            'Cache-Control'         => 'must-revalidate, post-check=0, pre-check=0',
            'Content-Type'          => Storage::mimeType($filePath),
            'Content-Length'        => Storage::size($filePath),
            'Content-Disposition'   => 'attachment; filename="' . basename($filePath) . '"',
            'Pragma'                => 'public',
        ]);
    }

    /**
     * Show the application dashboard.
     *
     * @return \Illuminate\Contracts\Support\Renderable
     */
    public function viewFile(Request $request)
    {
        if (Storage::exists('books/'. str_replace('&amp;', '&', $request->file))) {
            $filePath = 'books/'. str_replace('&amp;', '&', $request->file);
            $filename = explode('.', basename($filePath))[0];
        } elseif (Storage::exists('books_draft/'. str_replace('&amp;', '&', $request->file))) {
            $filePath = 'books_draft/'. str_replace('&amp;', '&', $request->file);
            $filename = explode('.', basename($filePath))[0];
        } else {
            $filePath = 'tmp/books_tmp/'. str_replace('&amp;', '&', $request->file);
            $filename = explode('.', basename($filePath))[0];
        }

        $encryptedContents = Storage::get($filePath);
        $decryptedContents = Crypt::decrypt($encryptedContents);
        return response()->make($decryptedContents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'. $filename .'.pdf"'
        ]);
    }

    /**
     * reject a newly created resource in storage.
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function reject(Request $request): JsonResponse
    {
        abort_unless((int) $request->user()->role === 0, 403);
        $logs = new Logs(Arr::last(explode("\\", get_class())) . 'Log');
        $logs->write(__FUNCTION__, 'START');

        $result['status'] = 200;
        $result['message'] = '';
        try {
            DB::enableQueryLog();

            foreach (request()->request->all() as $key => $value) {
                $reject = DB::table('tbook_draft')
                    ->where('book_id', $value)
                    ->where('status', '2')
                    ->update([
                        'status' => '5',
                        'updatedate' => Carbon::now('Asia/Jakarta'),
                        'updateby' => auth()->user()->email
                    ]);
            }
            
            if ($reject) {
                $logs->write("INFO", "Successfully Reject");

                $result['status'] = 201;
                $result['message'] = "Successfully Reject.";
            }

            $queries = DB::getQueryLog();
            for ($q = 0; $q < count($queries); $q++) {
                $logs->write('BINDING', '[' . implode(', ', $queries[$q]['bindings']) . ']');
                $logs->write('SQL', $queries[$q]['query']);
            }
        } catch (Throwable $th) {
            $logs->write("ERROR", $th->getMessage());

            $result['message'] = "Failed Reject.<br>" . $th->getMessage();
        }

        return response()->json($result['message'], $result['status']);
    }
}
