<?php

namespace App\Http\Controllers;

use App\Imports\ProductsImport;
use App\Rules\Utf8Text;
use App\Support\ClientMode;
use Illuminate\Http\Request;
use App\Models\Product;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;

use Maatwebsite\Excel\Facades\Excel; // <-- use Facade here


class ProductController extends Controller
{
    // Get all products

    public function index(Request $request)
    {
        $products = $this->castProducts(
            DB::table('products')->select($this->columns())->orderBy('prd_no')->get()
        );
        // The phones download this list at every refresh. With the ETag they
        // send back (If-None-Match), an unchanged list is answered with an
        // empty 304: nothing to download, nothing to merge.
        $json = json_encode($products, JSON_UNESCAPED_UNICODE);
        $etag = '"' . md5($json) . '"';
        $sent = array_map('trim', explode(',', (string) $request->header('If-None-Match', '')));
        if (in_array($etag, $sent, true)) {
            return response('', 304)->header('ETag', $etag);
        }
        return response($json, 200)
            ->header('Content-Type', 'application/json')
            ->header('ETag', $etag);
    }

    /** Listed columns; prd_barcode only once its migration ran. */
    private function columns(): array
    {
        $cols = ['prd_no', 'prd_nom', 'prd_qte', 'prd_qr'];
        if (\Illuminate\Support\Facades\Schema::hasColumn('products', 'prd_barcode')) {
            $cols[] = 'prd_barcode';
        }
        return $cols;
    }

    // Mirror the Product model casts (prd_no/prd_nom string, prd_qte float).
    private function castProducts($rows)
    {
        foreach ($rows as $r) {
            $r->prd_no = (string) $r->prd_no;
            $r->prd_nom = $r->prd_nom === null ? null : (string) $r->prd_nom;
            $r->prd_qte = $r->prd_qte === null ? null : (float) $r->prd_qte;
            if (property_exists($r, 'prd_barcode')) {
                $r->prd_barcode = $r->prd_barcode === null || $r->prd_barcode === '' ? null : (string) $r->prd_barcode;
            }
        }
        return $rows;
    }

    public function limit(Request $request)
    {
        $limit = (int) $request->query('limit', 100);
        $offset = (int) $request->query('offset', 0);

        $maxLimit = 1000;
        if ($limit < 1) {
            $limit = 1;
        } elseif ($limit > $maxLimit) {
            $limit = $maxLimit;
        }

        if ($offset < 0) {
            $offset = 0;
        }

        $total = DB::table('products')->count();
        $query = DB::table('products')->select($this->columns());
        // Optional sort for the Windows product table (click on a column
        // header). Only listed columns are accepted; without `sort` the order
        // stays as before, so older builds are unchanged.
        $sortable = ['prd_no', 'prd_nom', 'prd_qte', 'prd_barcode'];
        $sort = $request->query('sort');
        if (is_string($sort) && in_array($sort, $sortable, true) && in_array($sort, $this->columns(), true)) {
            $dir = strtolower((string) $request->query('dir', 'asc')) === 'desc' ? 'desc' : 'asc';
            $query->orderBy($sort, $dir)->orderBy('prd_no', $dir);
        }
        $products = $this->castProducts($query->skip($offset)->take($limit)->get());

        return response()->json([
            'data' => $products,
            'total' => $total,
            'offset' => $offset,
            'limit' => $limit,
        ]);
    }

    // Import products from Excel
    // public function import(Request $request)
    // {
    //     $request->validate([
    //         'file' => 'required|mimes:xlsx,csv',
    //     ]);

    //     Excel::import(new ProductsImport, $request->file('file'));

    //     return response()->json(['message' => 'Products imported successfully']);
    // }

    public function import(Request $request)
    {
        ini_set('max_execution_time', 3600); // 60 minutes
        ini_set('memory_limit', '1024M');   // increase memory if needed

        $validator = Validator::make($request->all(), [
            'file' => 'required|file|mimes:csv,txt',
            'code_column' => 'nullable|string|max:100',
            'designation_column' => 'nullable|string|max:100',
            'qte_column' => 'nullable|string|max:100',
            // Optional: header of the column holding the existing barcode.
            'barcode_column' => 'nullable|string|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $file = $request->file('file');
        $delimiter = ProductsImport::detectDelimiter($file->getRealPath());
        $encoding = ProductsImport::detectEncoding($file->getRealPath());
        if ($encoding === null) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => ['file' => [
                    'The file encoding is not recognised (neither UTF-8 nor Windows-1252). '
                    . 'Save it from Excel as "CSV UTF-8 (délimité par des virgules)" and import it again.',
                ]],
            ], 422);
        }

        // Optional CSV header names (lowercased), defaulting to code / designation / qte.
        $import = new ProductsImport(
            $request->input('code_column'),
            $request->input('designation_column'),
            $request->input('qte_column'),
            $delimiter,
            $encoding,
            $request->input('barcode_column'),
        );

        try {
            Excel::import($import, $file);
            $body = ['data' => $import->results];
            if ($import->missingBarcodeColumn()) {
                $body['warnings'] = ['The barcode column "' . $request->input('barcode_column')
                    . '" was not found in the file: no barcode was imported.'];
            }
            return response()->json($body, 201);
        } catch (\Throwable $e) {
            // The exception message may contain SQL and row data: log it,
            // do not send it to the client.
            \Illuminate\Support\Facades\Log::error('products import failed', ['exception' => $e]);
            return response()->json([
                'error' => 'Import failed',
                'details' => class_basename($e),
            ], 500);
        }
    }



    // Get single product
    public function show($prd_no)
    {
        $product = Product::find($prd_no);
        if (!$product) {
            return response()->json(['message' => 'Product not found'], 404);
        }
        return response()->json($product);
    }

    // Create new product
    public function store(Request $request)
    {
        $request->validate([
            'prd_no'  => 'required|string|max:255|unique:products,prd_no',
            'prd_nom' => ['required', 'string', 'max:255', new Utf8Text()],
            'prd_qte' => 'nullable|numeric',
            'prd_qr'  => ['nullable', 'string', new Utf8Text()],
            'prd_barcode' => ['nullable', 'string', 'max:191', new Utf8Text()],
        ]);
        if ($taken = $this->barcodeTaken($request->prd_barcode, null)) {
            return $taken;
        }

        $product = Product::create([
            'prd_no'  => $request->prd_no,
            'prd_nom' => $request->prd_nom,
            'prd_qte' => $request->prd_qte,
            'prd_qr'  => $request->prd_qr,
            'prd_barcode' => $this->cleanBarcode($request->prd_barcode),
        ]);

        return response()->json($product, 201);
    }

    // Update product
    public function update(Request $request, $prd_no)
    {
        // Employees may only record a product's QR value (mobile app);
        // anything else is reserved to administrators.
        if (!$this->isLegacy($request) && !$this->actorIsAdmin($request)
            && collect($request->except(['prd_qr']))->isNotEmpty()) {
            return response()->json([
                'status' => 'error',
                'code' => 'admin_required',
                'message' => 'Only the QR value of a product can be changed from the mobile application.',
            ], 403);
        }

        // Barcode clients do not generate QR labels: an employee may not
        // record a QR value (administrators still can).
        if (!$this->isLegacy($request) && !$this->actorIsAdmin($request)
            && $request->has('prd_qr') && !ClientMode::qrGenerationEnabled()) {
            return $this->qrGenerationDisabled();
        }

        $product = Product::find($prd_no);
        if (!$product) {
            return response()->json(['message' => 'Product not found'], 404);
        }

        $request->validate([
            'prd_qte' => 'nullable|numeric',
            'prd_qr' => ['nullable', 'string', new Utf8Text()],
            'prd_barcode' => ['nullable', 'string', 'max:191', new Utf8Text()],
        ]);

        // prd_qr holds the full QR payload, "<prd_no> / <designation>"
        // (see docs/PRODUCTS_ENCODING.md): it is stored whole, never cut.
        // Only touched when the client sends it, so a quantity-only update
        // does not erase the recorded QR.
        $data = [];
        if ($request->has('prd_qr')) {
            $data['prd_qr'] = $request->prd_qr;
        }

        // Only touch prd_qte when the client sends it, so QR updates
        // from the mobile app never wipe the imported quantity.
        if ($request->has('prd_qte')) {
            $data['prd_qte'] = $request->prd_qte;
        }

        // Barcode: administrators only (the employee check above refuses
        // any other field); an empty value removes it.
        if ($request->has('prd_barcode')) {
            if ($taken = $this->barcodeTaken($request->prd_barcode, $prd_no)) {
                return $taken;
            }
            $data['prd_barcode'] = $this->cleanBarcode($request->prd_barcode);
        }

        $product->update($data);

        return response()->json($product, 200);
    }

    private function cleanBarcode($value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    /** 409 when another product already has this barcode. */
    private function barcodeTaken($barcode, ?string $exceptPrdNo)
    {
        $barcode = $this->cleanBarcode($barcode);
        if ($barcode === null) {
            return null;
        }
        $owner = Product::where('prd_barcode', $barcode)
            ->when($exceptPrdNo !== null, fn ($q) => $q->where('prd_no', '!=', $exceptPrdNo))
            ->value('prd_no');
        if ($owner === null) {
            return null;
        }
        return response()->json([
            'status' => 'error',
            'code' => 'barcode_taken',
            'message' => "Barcode {$barcode} is already used by product {$owner}.",
        ], 409);
    }

    // Delete product
    public function destroy($prd_no)
    {
        $product = Product::find($prd_no);
        if (!$product) {
            return response()->json(['message' => 'Product not found'], 404);
        }
        if ($inUse = $this->refusalIfInUse('product', ['invontaie' => 'inv_prd_no', 'gestqr' => 'gqr_prd_no'], $prd_no)) {
            return $inUse;
        }

        $product->delete();
        return response()->json(['message' => 'Product deleted successfully']);
    }

    public function search($searchQuery)
    {
        // 1. Récupérer la chaîne de recherche en utilisant la clé 'searchQuery'
        // Utilisation de trim() pour nettoyer les espaces superflus, y compris les guillemets.
        $searchString = trim($searchQuery, '"');

        $query = Product::query();

        // 2. Vérifier si la chaîne de recherche est présente et non vide
        if (!empty($searchString)) {

            // Nettoyer et diviser la chaîne en fragments (ex: 'ca 35 vte' -> ['ca', '35', 'vte'])
            // array_filter supprime les entrées vides résultant d'espaces multiples
            $fragments = array_filter(explode(' ', $searchString));

            // ...
            if (!empty($fragments)) {

                // Utilisation d'un groupe WHERE pour gérer la logique AND entre les fragments
                $query->where(function ($parent) use ($fragments) {

                    foreach ($fragments as $fragment) {

                        $pattern = '%' . $fragment . '%';

                        // each fragment must match -> AND
                        $parent->where(function ($q) use ($pattern) {
                            $q->where('prd_no', 'LIKE', $pattern)
                                ->orWhere('prd_nom', 'LIKE', $pattern)
                                ->orWhere('prd_barcode', 'LIKE', $pattern);
                        });
                    }
                });
            }
            // ...
        }

        // 3. Exécution et retour des résultats
        $products = $query->get();

        return response()->json([
            'org' => $searchQuery,
            'triming' => $searchString,
            'data' => $products,
            'count' => $products->count(),
        ]);
    }
}
