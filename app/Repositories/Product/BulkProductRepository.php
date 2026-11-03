<?php

namespace App\Repositories\Product;

use App\Helpers\Helper;
use App\Http\Resources\Product\Bulk\BulkProductCollection;
use App\Http\Resources\Product\Bulk\BulkProductResource;
use App\Http\Resources\Product\Bulk\PublicBulkProductResource;
use App\Models\Product\Bulk\BulkProduct;
use Illuminate\Support\Facades\Storage;
use App\Repositories\Product\Interface\BulkProductRepositoryInterface;
use Illuminate\Http\Response;

class BulkProductRepository implements BulkProductRepositoryInterface
{
    public function all($request)
    {

        if($request->input('all', '') == 1) {
            $product_list = BulkProduct::where('visibility','open')->get();
        } else {
            $product_list = BulkProduct::where('visibility','open')->orderBy('created_at', 'desc')->paginate(10);
        }

        if (count($product_list) > 0) {
            return new BulkProductCollection($product_list);
        } else {
            return Helper::success(Response::$statusTexts[Response::HTTP_NO_CONTENT], Response::HTTP_NO_CONTENT);
        }
    }

    public function getAllWithVisibility($request)
    {

        $query = BulkProduct::query();
        if ($request->filled('products_name')) {
            $query->where('name', 'like', '%' . $request->products_name . '%');
        }

        if ($request->filled('product_category_id')) {
            $query->whereHas('categories', function ($q) use ($request) {
                $q->where('categories.id', $request->product_category_id); // Specify the table name
            });
        }

        if ($request->input('all', false)) {
            $product_list = $query->get();
        } else {
            $product_list = Helper::paginate($query->get());
        }

        if (count($product_list) > 0) {
            return new BulkProductCollection($product_list);
        } else {
            return Helper::success(Response::$statusTexts[Response::HTTP_NO_CONTENT], Response::HTTP_NO_CONTENT);
        }
    }

    public function filter($request)
    {
        $query = BulkProduct::query();
        $query->where('visibility','open');
        if ($request->filled('products_name')) {
            $query->where('name', 'like', '%' . $request->products_name . '%');
        }

        if ($request->filled('product_category_id')) {
            $query->whereHas('categories', function ($q) use ($request) {
                $q->where('categories.id', $request->product_category_id); // Specify the table name
            });
        }


        if ($request->input('all', false)) {
            $product_list = $query->get();
        } else {
            $product_list = Helper::paginate($query->get(),12);
        }

        if ($product_list->isNotEmpty()) {
            return new BulkProductCollection($product_list);
        } else {
            return Helper::success(Response::$statusTexts[Response::HTTP_NO_CONTENT], Response::HTTP_NO_CONTENT);
        }
    }

    public function findById($id)
    {
        $product = BulkProduct::find($id);
        // A "removed" product (e.g. taken down after a DMCA notice) is not
        // public: only admins can still load it, to edit or restore it.
        if ($product && $product->visibility === 'removed' && optional(auth('sanctum')->user())->user_level_id != 1) {
            return Helper::error('This product is no longer available', Response::HTTP_NOT_FOUND);
        }
        if ($product) {
            return new PublicBulkProductResource($product);
        } else {
            return Helper::success(Response::$statusTexts[Response::HTTP_NO_CONTENT], Response::HTTP_NO_CONTENT);
        }
    }


    public function store($request)
    {
        
        $product = new BulkProduct();
        $product->name = $request->name;
        $product->description = $request->description;
        $product->price = $request->price;
        $product->gateway_fee = $request->gateway_fee;
        $product->bulk_type = $request->bulk_type;
        $product->tag_id = $request->tag_id;
        $product->payment_method = $request->payment_method;
        $product->minimum_quantity = $request->minimum_quantity ?? 0;
        $product->maximum_quantity = $request->maximum_quantity ?? 0;
        $product->service_info = $this->sanitizeServiceInfo($request->service_info);
        $product->visibility = $request->visibility;
        $product->serial = $request->serial ?? null;
        $product->serial_count = $request->serial ? count(array_filter(explode("\n", $request->serial), 'trim')) : 0;
        $product->is_manually_out_of_stock = $request->has('is_manually_out_of_stock') ? (bool) $request->is_manually_out_of_stock : false;


        if ($request->hasFile('image')) {
            $image = $request->file('image');
            $disk = Storage::disk('s3');
            if ($product->image && $disk->exists($product->image)) {
                $disk->delete($product->image);
            }

            $image = $request->file('image');
            $filename = 'product/image/' . uniqid() . '.' . $image->getClientOriginalExtension();
            $disk->put($filename, file_get_contents($image));
            $product->image = $filename;
        }

        if ($product->save()) {
            $categories = json_decode($request->categories);
            $product->categories()->attach($categories);

            activity('bulk_product')->causedBy($product)->performedOn($product)->log('created');
            return new BulkProductResource($product);
        } else {
            return Helper::error(Response::$statusTexts[Response::HTTP_NO_CONTENT], Response::HTTP_NO_CONTENT);
        }
    }
    public function update($request)
    {
        $product = BulkProduct::find($request->id);
        $product->name = $request->name;
        $product->description = $request->description;
        $product->price = $request->price;
        $product->gateway_fee = $request->gateway_fee;
        $product->tag_id = $request->tag_id;
        $product->payment_method = $request->payment_method;
        $product->service_info = $this->sanitizeServiceInfo($request->service_info);
        $product->visibility = $request->visibility;

        if($product->bulk_type == 'serial_based'){
            $product->minimum_quantity = $request->minimum_quantity ?? 0;
            $product->maximum_quantity = $request->maximum_quantity ?? 0;
            $product->serial = $request->serial;
            $product->serial_count = count(array_filter(explode("\n", $request->serial), 'trim'));
        }

        if ($request->has('is_manually_out_of_stock')) {
            $product->is_manually_out_of_stock = (bool) $request->is_manually_out_of_stock;
        }

        if ($request->hasFile('image')) {
            $image = $product->file('image');
            $disk = Storage::disk('s3');
            if ($product->image && $disk->exists($product->image)) {
                $disk->delete($product->image);
            }

            $image = $request->file('image');
            $filename = 'product/image/' . uniqid() . '.' . $image->getClientOriginalExtension();
            $disk->put($filename, file_get_contents($image));
            $product->image = $filename;
        }

        $product->categories()->sync($request->categories);
        if ($product->save()) {
            activity('bulk_product')->causedBy($product)->performedOn($product)->log('update');
            return new BulkProductResource($product);
        } else {
            return Helper::error(Response::$statusTexts[Response::HTTP_NO_CONTENT], Response::HTTP_NO_CONTENT);
        }
    }

    public function delete($bulk_product_id){
        $product = BulkProduct::find($bulk_product_id);
        if ($product) {
            $product->categories()->detach();
            $product->delete();
            return Helper::success(Response::$statusTexts[Response::HTTP_OK], Response::HTTP_OK);
        } else {
            return Helper::error(Response::$statusTexts[Response::HTTP_NO_CONTENT], Response::HTTP_NO_CONTENT);
        }
    }

    /**
     * FormData in the admin panel serializes a missing value as the literal
     * string "null"/"undefined" — never store those as service info.
     */
    private function sanitizeServiceInfo($value)
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || strcasecmp($trimmed, 'null') === 0 || strcasecmp($trimmed, 'undefined') === 0) {
            return null;
        }

        return $value;
    }

}
