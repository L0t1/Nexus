<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportController extends Controller
{
    /**
     * Export orders as CSV.
     */
    public function orders(Request $request): StreamedResponse
    {
        $merchant = $request->user()->merchant;

        $query = $merchant->orders()
            ->with('contact:id,name,phone')
            ->when($request->input('status'), fn ($q, $s) => $q->where('fulfillment_status', $s))
            ->when($request->input('payment'), fn ($q, $p) => $q->where('payment_status', $p))
            ->when($request->input('from'), fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($request->input('to'), fn ($q, $d) => $q->where('created_at', '<=', $d))
            ->latest();

        return $this->streamCsv(
            'orders-'.now()->format('Y-m-d').'.csv',
            ['Order #', 'Customer', 'Phone', 'City', 'Items', 'Subtotal', 'Shipping', 'Total', 'Payment Method', 'Payment Status', 'Fulfillment Status', 'Tracking #', 'Created'],
            $query,
            function (Order $order) {
                $items = collect($order->items ?? [])->map(fn ($i) => ($i['qty'] ?? 1).'x '.($i['name'] ?? 'Item'))->implode(', ');

                return [
                    $order->order_number,
                    $order->customer_name,
                    $order->customer_phone,
                    $order->shipping_city ?? '',
                    $items,
                    $order->subtotal,
                    $order->shipping_cost,
                    $order->total,
                    $order->payment_method,
                    $order->payment_status,
                    $order->fulfillment_status,
                    $order->tracking_number ?? '',
                    $order->created_at->format('Y-m-d H:i'),
                ];
            }
        );
    }

    /**
     * Export contacts as CSV.
     */
    public function contacts(Request $request): StreamedResponse
    {
        $merchant = $request->user()->merchant;

        $query = $merchant->contacts()
            ->with('tags:id,name')
            ->when($request->input('platform'), fn ($q, $p) => $q->where('platform', $p))
            ->when($request->input('tag'), function ($q, $tagId) {
                $q->whereHas('tags', fn ($t) => $t->where('tags.id', $tagId));
            })
            ->latest();

        return $this->streamCsv(
            'contacts-'.now()->format('Y-m-d').'.csv',
            ['Name', 'Phone', 'Email', 'Platform', 'City', 'Neighborhood', 'Street', 'Tags', 'Total Orders', 'Total Spent', 'Notes', 'Created'],
            $query,
            function (Contact $contact) {
                return [
                    $contact->name ?? '',
                    $contact->phone ?? '',
                    $contact->email ?? '',
                    $contact->platform ?? '',
                    $contact->city ?? '',
                    $contact->neighborhood ?? '',
                    $contact->street_address ?? '',
                    $contact->tags->pluck('name')->implode(', '),
                    $contact->total_orders,
                    $contact->total_spent,
                    $contact->notes ?? '',
                    $contact->created_at->format('Y-m-d H:i'),
                ];
            }
        );
    }

    /**
     * Export products as CSV.
     */
    public function products(Request $request): StreamedResponse
    {
        $merchant = $request->user()->merchant;

        $query = $merchant->products()->latest();

        return $this->streamCsv(
            'products-'.now()->format('Y-m-d').'.csv',
            ['Name', 'SKU', 'Category', 'Description', 'Price', 'Cost price', 'Stock on hand', 'Reserved', 'Available', 'Active', 'Created'],
            $query,
            function (Product $product) {
                return [
                    $product->name,
                    $product->sku ?? '',
                    $product->category ?? '',
                    $product->description ?? '',
                    $product->price,
                    $product->cost_price ?? '',
                    $product->stock,
                    $product->reserved,
                    $product->available,
                    $product->is_active ? 'Yes' : 'No',
                    $product->created_at->format('Y-m-d H:i'),
                ];
            }
        );
    }

    /**
     * Customer names and notes come from public forms and chats. A cell that a
     * spreadsheet would read as a formula (=, +, -, @) gets a leading quote, so
     * opening an export never runs one. Plain numbers and phone numbers stay as they are.
     */
    public static function safeCell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }
        if (preg_match('/^[+-][0-9 ().-]*$/', $value)) {
            return $value;
        }

        return in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    /**
     * Generic CSV streaming helper. Chunks 500 at a time to avoid memory issues.
     */
    private function streamCsv(string $filename, array $headers, $query, callable $rowMapper): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $query, $rowMapper) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, $headers);

            $query->chunk(500, function ($rows) use ($handle, $rowMapper) {
                foreach ($rows as $row) {
                    fputcsv($handle, array_map(self::safeCell(...), $rowMapper($row)));
                }
            });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv',
        ]);
    }
}
