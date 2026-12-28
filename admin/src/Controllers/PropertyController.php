<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Property;
use App\Models\PropertyBlackout;
use App\Models\PropertyImage;
use App\Models\PropertyRate;
use App\Services\PrivateStorage;
use DateTimeImmutable;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;

class PropertyController
{
    public const MAX_IMAGE_BYTES = 5242880; // 5 MB

    private const ALLOWED_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png'];

    private const ALLOWED_IMAGE_MIMES = [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
    ];

    private string $basePath;
    private PrivateStorage $uploadHelper;

    public function __construct(?string $basePath = null, ?PrivateStorage $uploadHelper = null)
    {
        $resolved = $basePath !== null && $basePath !== ''
            ? $basePath
            : dirname(__DIR__, 3);
        $this->basePath = rtrim($resolved, '/');
        $this->uploadHelper = $uploadHelper ?? new PrivateStorage();
    }

    public function index(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $query = Property::with(['images', 'blackouts'])->orderBy('created_at', 'desc');

        if (!empty($params['status'])) {
            $query->where('status', $params['status']);
        }

        if (!empty($params['type'])) {
            $query->where('type', $params['type']);
        }

        if (!empty($params['district'])) {
            $query->where('district', $params['district']);
        }

        if (isset($params['is_available']) && $params['is_available'] !== '') {
            $query->where('is_available', $this->toBool($params['is_available']));
        }

        if (!empty($params['search'])) {
            $search = trim((string) $params['search']);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('slug', 'like', "%{$search}%")
                    ->orWhere('district', 'like', "%{$search}%")
                    ->orWhere('address', 'like', "%{$search}%");
            });
        }

        $properties = $query->get();

        return $this->json($response, [
            'properties' => $properties->map(fn (Property $p) => $this->formatSummary($p))->toArray(),
            'total' => $properties->count(),
            'types' => Property::TYPES,
            'districts' => Property::DISTRICTS,
            'statuses' => Property::STATUSES,
        ]);
    }

    public function stats(Request $request, Response $response): Response
    {
        return $this->json($response, [
            'total' => Property::count(),
            'published' => Property::where('status', Property::STATUS_PUBLISHED)->count(),
            'draft' => Property::where('status', Property::STATUS_DRAFT)->count(),
            'available' => Property::where('is_available', true)->count(),
            'unavailable' => Property::where('is_available', false)->count(),
        ]);
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        $property = Property::with(['images', 'blackouts', 'rates', 'creator', 'updater'])->find($args['id']);
        if (!$property) {
            return $this->json($response, ['error' => 'Property not found'], 404);
        }

        return $this->json($response, [
            'property' => $this->formatDetail($property),
        ]);
    }

    public function store(Request $request, Response $response): Response
    {
        $data = (array) ($request->getParsedBody() ?? []);
        $userId = $request->getAttribute('user_id');

        $validated = $this->validatePropertyPayload($data, null);
        if (isset($validated['error'])) {
            return $this->json($response, ['error' => $validated['error']], $validated['status']);
        }

        $payload = $validated['data'];
        $rates = $payload['rates'] ?? null;
        unset($payload['rates']);
        $payload['created_by'] = $userId;
        $payload['updated_by'] = $userId;

        $property = Property::create($payload);
        if ($rates !== null) {
            $this->syncRates($property, $rates);
        }
        $property->load(['images', 'blackouts', 'rates']);

        return $this->json($response, [
            'success' => true,
            'message' => 'Property created successfully',
            'property' => $this->formatDetail($property),
        ], 201);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $property = Property::find($args['id']);
        if (!$property) {
            return $this->json($response, ['error' => 'Property not found'], 404);
        }

        $data = (array) ($request->getParsedBody() ?? []);
        $userId = $request->getAttribute('user_id');

        $validated = $this->validatePropertyPayload($data, $property);
        if (isset($validated['error'])) {
            return $this->json($response, ['error' => $validated['error']], $validated['status']);
        }

        $payload = $validated['data'];
        $rates = $payload['rates'] ?? null;
        unset($payload['rates']);

        $property->fill($payload);
        $property->updated_by = $userId;
        $property->save();
        if ($rates !== null) {
            $this->syncRates($property, $rates);
        }
        $property->load(['images', 'blackouts', 'rates']);

        return $this->json($response, [
            'success' => true,
            'message' => 'Property updated successfully',
            'property' => $this->formatDetail($property),
        ]);
    }

    public function toggleStatus(Request $request, Response $response, array $args): Response
    {
        $property = Property::find($args['id']);
        if (!$property) {
            return $this->json($response, ['error' => 'Property not found'], 404);
        }

        $data = (array) ($request->getParsedBody() ?? []);
        if (!empty($data['status'])) {
            if (!in_array($data['status'], Property::STATUSES, true)) {
                return $this->json($response, ['error' => 'Invalid status'], 400);
            }
            $newStatus = $data['status'];
        } else {
            $newStatus = $property->status === Property::STATUS_PUBLISHED
                ? Property::STATUS_DRAFT
                : Property::STATUS_PUBLISHED;
        }

        $property->status = $newStatus;
        $property->updated_by = $request->getAttribute('user_id');
        $property->save();

        return $this->json($response, [
            'success' => true,
            'status' => $property->status,
            'message' => "Property status updated to {$property->status}",
        ]);
    }

    public function destroy(Request $request, Response $response, array $args): Response
    {
        $property = Property::with('images')->find($args['id']);
        if (!$property) {
            return $this->json($response, ['error' => 'Property not found'], 404);
        }

        if ($property->bookings()->exists()) {
            return $this->json($response, [
                'error' => 'Cannot delete a property with existing bookings. Unpublish or mark unavailable instead.',
            ], 409);
        }

        foreach ($property->images as $image) {
            $this->deleteImageFile($image->file_path);
        }

        $property->images()->delete();
        $property->blackouts()->delete();
        PropertyRate::where('property_id', $property->id)->delete();
        $property->delete();

        return $this->json($response, [
            'success' => true,
            'message' => 'Property deleted successfully',
        ]);
    }

    public function uploadImage(Request $request, Response $response, array $args): Response
    {
        $property = Property::find($args['id']);
        if (!$property) {
            return $this->json($response, ['error' => 'Property not found'], 404);
        }

        // Guard against requests truncated by PHP when Content-Length exceeds post_max_size.
        $oversizedError = $this->uploadHelper->detectOversizedPost($request);
        if ($oversizedError !== null) {
            return $this->json($response, ['error' => $oversizedError], 413);
        }

        $uploadedFiles = $request->getUploadedFiles();
        $uploadedFile = $uploadedFiles['image'] ?? $uploadedFiles['file'] ?? null;
        if (!$uploadedFile instanceof UploadedFileInterface) {
            return $this->json($response, ['error' => 'No image file was attached to the request.'], 400);
        }

        if ($uploadedFile->getError() !== UPLOAD_ERR_OK) {
            $error = $uploadedFile->getError();
            $status = in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 413 : 400;

            return $this->json($response, [
                'error' => $this->uploadHelper->describeUploadError($error),
                'upload_error_code' => $error,
            ], $status);
        }

        $size = (int) ($uploadedFile->getSize() ?? 0);
        if ($size <= 0) {
            return $this->json($response, ['error' => 'Uploaded image is empty.'], 400);
        }

        if ($size > self::MAX_IMAGE_BYTES) {
            return $this->json($response, [
                'error' => sprintf(
                    'Image exceeds maximum allowed size of %s.',
                    $this->uploadHelper->formatBytes(self::MAX_IMAGE_BYTES)
                ),
            ], 413);
        }

        $extension = strtolower(pathinfo((string) ($uploadedFile->getClientFilename() ?? ''), PATHINFO_EXTENSION));
        if (!in_array($extension, self::ALLOWED_IMAGE_EXTENSIONS, true)) {
            return $this->json($response, ['error' => 'Only JPG and PNG images are allowed.'], 400);
        }

        $uploadDir = $this->basePath . '/pub/properties/';
        if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
            return $this->json($response, ['error' => 'Unable to prepare property images directory.'], 500);
        }

        $filename = sprintf(
            'property_%d_%s_%s.%s',
            $property->id,
            date('YmdHis'),
            bin2hex(random_bytes(8)),
            $extension
        );
        $targetPath = $uploadDir . $filename;
        $uploadedFile->moveTo($targetPath);

        $detectedMime = $this->uploadHelper->detectMimeType($targetPath);
        if (!in_array($detectedMime, self::ALLOWED_IMAGE_MIMES[$extension] ?? [], true)) {
            @unlink($targetPath);

            return $this->json($response, ['error' => 'File content does not match a valid JPG or PNG image.'], 400);
        }

        $data = (array) ($request->getParsedBody() ?? []);
        $maxSort = (int) ($property->images()->max('sort_order') ?? -1);
        $sortOrder = isset($data['sort_order']) && is_numeric($data['sort_order'])
            ? (int) $data['sort_order']
            : $maxSort + 1;

        $image = PropertyImage::create([
            'property_id' => $property->id,
            'file_path' => '/pub/properties/' . $filename,
            'sort_order' => $sortOrder,
        ]);

        return $this->json($response, [
            'success' => true,
            'message' => 'Image uploaded successfully',
            'image' => [
                'id' => $image->id,
                'file_path' => $image->file_path,
                'url' => $image->getUrl(),
                'sort_order' => (int) $image->sort_order,
            ],
        ], 201);
    }

    public function deleteImage(Request $request, Response $response, array $args): Response
    {
        $image = PropertyImage::where('property_id', $args['id'])
            ->where('id', $args['imageId'])
            ->first();

        if (!$image) {
            return $this->json($response, ['error' => 'Image not found'], 404);
        }

        $this->deleteImageFile($image->file_path);
        $image->delete();

        return $this->json($response, [
            'success' => true,
            'message' => 'Image deleted successfully',
        ]);
    }

    public function listBlackouts(Request $request, Response $response, array $args): Response
    {
        $property = Property::find($args['id']);
        if (!$property) {
            return $this->json($response, ['error' => 'Property not found'], 404);
        }

        $blackouts = $property->blackouts()->get()->map(fn (PropertyBlackout $b) => $this->formatBlackout($b));

        return $this->json($response, ['blackouts' => $blackouts->toArray()]);
    }

    public function storeBlackout(Request $request, Response $response, array $args): Response
    {
        $property = Property::find($args['id']);
        if (!$property) {
            return $this->json($response, ['error' => 'Property not found'], 404);
        }

        $data = (array) ($request->getParsedBody() ?? []);
        $validated = $this->validateBlackoutPayload($data);
        if (isset($validated['error'])) {
            return $this->json($response, ['error' => $validated['error']], 400);
        }

        $blackout = PropertyBlackout::create([
            'property_id' => $property->id,
            'start_date' => $validated['data']['start_date'],
            'end_date' => $validated['data']['end_date'],
            'reason' => $validated['data']['reason'],
            'created_by' => $request->getAttribute('user_id'),
        ]);

        return $this->json($response, [
            'success' => true,
            'message' => 'Blackout added successfully',
            'blackout' => $this->formatBlackout($blackout),
        ], 201);
    }

    public function updateBlackout(Request $request, Response $response, array $args): Response
    {
        $blackout = PropertyBlackout::where('property_id', $args['id'])
            ->where('id', $args['blackoutId'])
            ->first();

        if (!$blackout) {
            return $this->json($response, ['error' => 'Blackout not found'], 404);
        }

        $data = (array) ($request->getParsedBody() ?? []);
        $validated = $this->validateBlackoutPayload($data);
        if (isset($validated['error'])) {
            return $this->json($response, ['error' => $validated['error']], 400);
        }

        $blackout->start_date = $validated['data']['start_date'];
        $blackout->end_date = $validated['data']['end_date'];
        $blackout->reason = $validated['data']['reason'];
        $blackout->save();

        return $this->json($response, [
            'success' => true,
            'message' => 'Blackout updated successfully',
            'blackout' => $this->formatBlackout($blackout),
        ]);
    }

    public function deleteBlackout(Request $request, Response $response, array $args): Response
    {
        $blackout = PropertyBlackout::where('property_id', $args['id'])
            ->where('id', $args['blackoutId'])
            ->first();

        if (!$blackout) {
            return $this->json($response, ['error' => 'Blackout not found'], 404);
        }

        $blackout->delete();

        return $this->json($response, [
            'success' => true,
            'message' => 'Blackout deleted successfully',
        ]);
    }

    /**
     * Validate create or update payload for a property.
     *
     * @return array{data?: array, error?: string, status?: int}
     */
    private function validatePropertyPayload(array $data, ?Property $existing): array
    {
        $isCreate = $existing === null;

        if ($isCreate) {
            foreach (['title', 'type', 'district', 'address', 'price_per_day', 'advance_amount'] as $required) {
                if (!isset($data[$required]) || trim((string) $data[$required]) === '') {
                    return ['error' => "Field '{$required}' is required", 'status' => 400];
                }
            }
        }

        $out = [];

        if ($isCreate || array_key_exists('title', $data)) {
            $title = trim((string) ($data['title'] ?? ''));
            if ($title === '' || strlen($title) > 255) {
                return ['error' => 'Title is required and must be 255 characters or less', 'status' => 400];
            }
            $out['title'] = $title;
        }

        if ($isCreate || array_key_exists('type', $data)) {
            $type = (string) ($data['type'] ?? '');
            if (!in_array($type, Property::TYPES, true)) {
                return ['error' => 'Invalid property type', 'status' => 400];
            }
            $out['type'] = $type;
        }

        if ($isCreate || array_key_exists('district', $data)) {
            $district = trim((string) ($data['district'] ?? ''));
            if (!in_array($district, Property::DISTRICTS, true)) {
                return ['error' => 'Invalid district', 'status' => 400];
            }
            $out['district'] = $district;
        }

        if ($isCreate || array_key_exists('address', $data)) {
            $address = trim((string) ($data['address'] ?? ''));
            if ($address === '') {
                return ['error' => 'Address is required', 'status' => 400];
            }
            $out['address'] = $address;
        }

        if (array_key_exists('rates', $data) || $isCreate) {
            $rates = $this->validateRatesPayload($data['rates'] ?? null);
            if (isset($rates['error'])) {
                return ['error' => $rates['error'], 'status' => 400];
            }
            $out['rates'] = $rates['rates'];
        }

        if ($isCreate || array_key_exists('price_per_day', $data)) {
            $price = $data['price_per_day'] ?? null;
            if (!is_numeric($price) || (float) $price <= 0) {
                return ['error' => 'Price per day must be greater than zero', 'status' => 400];
            }
            $out['price_per_day'] = round((float) $price, 2);
        }

        if ($isCreate || array_key_exists('advance_amount', $data)) {
            $advance = $data['advance_amount'] ?? null;
            if (!is_numeric($advance) || (float) $advance <= 0) {
                return ['error' => 'Advance amount must be greater than zero', 'status' => 400];
            }
            $out['advance_amount'] = round((float) $advance, 2);
        }

        if (array_key_exists('map_url', $data)) {
            $mapUrl = trim((string) ($data['map_url'] ?? ''));
            if ($mapUrl !== '') {
                $scheme = strtolower((string) parse_url($mapUrl, PHP_URL_SCHEME));
                if (!filter_var($mapUrl, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
                    return ['error' => 'Map URL must be a valid http or https URL', 'status' => 400];
                }
                if (strlen($mapUrl) > 500) {
                    return ['error' => 'Map URL must be 500 characters or less', 'status' => 400];
                }
            }
            $out['map_url'] = $mapUrl !== '' ? $mapUrl : null;
        }

        if (array_key_exists('description', $data)) {
            $desc = trim((string) ($data['description'] ?? ''));
            $out['description'] = $desc !== '' ? $desc : null;
        }

        $capacity = array_key_exists('capacity', $data)
            ? $data['capacity']
            : ($existing?->capacity ?? 1);
        if (!is_numeric($capacity) || (int) $capacity < 1 || (string) (int) $capacity !== (string) $capacity) {
            if (!is_int($capacity) && !ctype_digit((string) $capacity)) {
                return ['error' => 'Capacity must be an integer of at least 1', 'status' => 400];
            }
        }
        $capacityInt = (int) $capacity;
        if ($capacityInt < 1) {
            return ['error' => 'Capacity must be at least 1', 'status' => 400];
        }
        if ($isCreate || array_key_exists('capacity', $data)) {
            $out['capacity'] = $capacityInt;
        }

        $minStay = array_key_exists('min_stay_days', $data)
            ? $this->parseIntField($data['min_stay_days'])
            : ($existing?->min_stay_days ?? 1);
        $maxStay = array_key_exists('max_stay_days', $data)
            ? $this->parseIntField($data['max_stay_days'])
            : ($existing?->max_stay_days ?? 30);
        $advanceDays = array_key_exists('advance_booking_days', $data)
            ? $this->parseIntField($data['advance_booking_days'])
            : ($existing?->advance_booking_days ?? 90);
        $maintenanceDays = array_key_exists('maintenance_days', $data)
            ? $this->parseIntField($data['maintenance_days'])
            : ($existing?->maintenance_days ?? 1);

        if ($minStay === null || $minStay < 1) {
            return ['error' => 'Minimum stay days must be an integer of at least 1', 'status' => 400];
        }
        if ($maxStay === null || $maxStay < $minStay) {
            return ['error' => 'Maximum stay days must be an integer >= minimum stay days', 'status' => 400];
        }
        if ($advanceDays === null || $advanceDays < 1) {
            return ['error' => 'Advance booking days must be an integer of at least 1', 'status' => 400];
        }
        if ($maintenanceDays === null || $maintenanceDays < 0) {
            return ['error' => 'Maintenance days must be a non-negative integer', 'status' => 400];
        }

        if ($isCreate || array_key_exists('min_stay_days', $data)) {
            $out['min_stay_days'] = $minStay;
        }
        if ($isCreate || array_key_exists('max_stay_days', $data)) {
            $out['max_stay_days'] = $maxStay;
        }
        if ($isCreate || array_key_exists('advance_booking_days', $data)) {
            $out['advance_booking_days'] = $advanceDays;
        }
        if ($isCreate || array_key_exists('maintenance_days', $data)) {
            $out['maintenance_days'] = $maintenanceDays;
        }

        if ($isCreate || array_key_exists('status', $data)) {
            $status = (string) ($data['status'] ?? Property::STATUS_DRAFT);
            if (!in_array($status, Property::STATUSES, true)) {
                return ['error' => 'Invalid status', 'status' => 400];
            }
            $out['status'] = $status;
        }

        if ($isCreate || array_key_exists('is_available', $data)) {
            $out['is_available'] = $this->toBool($data['is_available'] ?? true);
        }

        if (array_key_exists('unavailable_reason', $data)) {
            $reason = trim((string) ($data['unavailable_reason'] ?? ''));
            if (strlen($reason) > 500) {
                return ['error' => 'Unavailable reason must be 500 characters or less', 'status' => 400];
            }
            $out['unavailable_reason'] = $reason !== '' ? $reason : null;
        }

        if ($isCreate || array_key_exists('amenities', $data)) {
            $out['amenities'] = $this->normalizeAmenities($data['amenities'] ?? []);
        }

        if ($isCreate || array_key_exists('slug', $data)) {
            $rawSlug = trim((string) ($data['slug'] ?? ''));
            if ($rawSlug !== '') {
                $slug = $this->slugify($rawSlug);
                if ($slug === '') {
                    return ['error' => 'Slug must contain alphanumeric characters', 'status' => 400];
                }
                $conflictQuery = Property::where('slug', $slug);
                if ($existing !== null) {
                    $conflictQuery->where('id', '!=', $existing->id);
                }
                if ($conflictQuery->exists()) {
                    return ['error' => 'A property with this slug already exists', 'status' => 409];
                }
                $out['slug'] = $slug;
            } elseif ($isCreate) {
                $out['slug'] = $this->generateUniqueSlug($out['title']);
            }
        }

        return ['data' => $out];
    }

    /**
     * @return array{data?: array, error?: string}
     */
    private function validateBlackoutPayload(array $data): array
    {
        $start = trim((string) ($data['start_date'] ?? ''));
        $end = trim((string) ($data['end_date'] ?? ''));
        $reason = trim((string) ($data['reason'] ?? ''));

        if ($start === '' || $end === '' || $reason === '') {
            return ['error' => 'start_date, end_date, and reason are required'];
        }

        $startDate = DateTimeImmutable::createFromFormat('!Y-m-d', $start);
        $endDate = DateTimeImmutable::createFromFormat('!Y-m-d', $end);
        if (
            !$startDate || $startDate->format('Y-m-d') !== $start
            || !$endDate || $endDate->format('Y-m-d') !== $end
        ) {
            return ['error' => 'Dates must be valid YYYY-MM-DD dates'];
        }

        if ($endDate < $startDate) {
            return ['error' => 'end_date cannot be before start_date'];
        }

        if (strlen($reason) > 500) {
            return ['error' => 'Reason must be 500 characters or less'];
        }

        return [
            'data' => [
                'start_date' => $start,
                'end_date' => $end,
                'reason' => $reason,
            ],
        ];
    }

    private function formatSummary(Property $property): array
    {
        $firstImage = $property->images->first();

        return [
            'id' => $property->id,
            'title' => $property->title,
            'slug' => $property->slug,
            'type' => $property->type,
            'type_label' => $property->getTypeLabel(),
            'district' => $property->district,
            'price_per_day' => (float) $property->price_per_day,
            'advance_amount' => $property->advance_amount !== null ? (float) $property->advance_amount : null,
            'capacity' => (int) $property->capacity,
            'is_available' => (bool) $property->is_available,
            'status' => $property->status,
            'images_count' => $property->images->count(),
            'blackouts_count' => $property->blackouts->count(),
            'primary_image_url' => $firstImage?->getUrl(),
            'created_at' => $property->created_at?->format('Y-m-d H:i:s'),
        ];
    }

    /** Labels (lower-case) that must always be present. */
    private const FIXED_RATE_LABELS = ['members', 'non members'];

    /**
     * @return array{rates?: list<array{label: string, amount: float}>, error?: string}
     */
    private function validateRatesPayload($raw): array
    {
        if ($raw === null || $raw === '') {
            $raw = [];
        }
        if (!is_array($raw)) {
            return ['error' => 'Rates must be a list of label and amount pairs.'];
        }
        if (count($raw) > 20) {
            return ['error' => 'A property can have at most 20 rates.'];
        }

        $rates = [];
        $fixedSeen = [];
        foreach (array_values($raw) as $row) {
            $label = is_array($row) ? trim((string) ($row['label'] ?? '')) : '';
            $amount = is_array($row) ? ($row['amount'] ?? null) : null;
            if ($label === '' && ($amount === null || $amount === '')) {
                continue;
            }
            if ($label === '' || mb_strlen($label) > 100) {
                return ['error' => 'Each rate needs a label of 100 characters or less.'];
            }
            if (!is_numeric($amount) || (float) $amount <= 0) {
                return ['error' => "The rate '{$label}' needs an amount greater than zero."];
            }
            $key = mb_strtolower($label);
            if (in_array($key, self::FIXED_RATE_LABELS, true)) {
                if (isset($fixedSeen[$key])) {
                    return ['error' => "'{$label}' can be listed only once."];
                }
                $fixedSeen[$key] = true;
            }
            $rates[] = ['label' => $label, 'amount' => round((float) $amount, 2)];
        }

        foreach (self::FIXED_RATE_LABELS as $fixed) {
            if (!isset($fixedSeen[$fixed])) {
                return ['error' => 'Members and Non members rates are required.'];
            }
        }

        return ['rates' => $rates];
    }

    /**
     * @param list<array{label: string, amount: float}> $rates
     */
    private function syncRates(Property $property, array $rates): void
    {
        $property->getConnection()->transaction(function () use ($property, $rates) {
            PropertyRate::where('property_id', $property->id)->delete();
            foreach ($rates as $index => $rate) {
                PropertyRate::create([
                    'property_id' => $property->id,
                    'label' => $rate['label'],
                    'amount' => $rate['amount'],
                    'sort_order' => $index,
                ]);
            }
        });
    }

    private function formatDetail(Property $property): array
    {
        return [
            'id' => $property->id,
            'title' => $property->title,
            'slug' => $property->slug,
            'type' => $property->type,
            'type_label' => $property->getTypeLabel(),
            'district' => $property->district,
            'address' => $property->address,
            'map_url' => $property->map_url,
            'description' => $property->description,
            'price_per_day' => (float) $property->price_per_day,
            'advance_amount' => $property->advance_amount !== null ? (float) $property->advance_amount : null,
            'capacity' => (int) $property->capacity,
            'amenities' => is_array($property->amenities) ? $property->amenities : [],
            'is_available' => (bool) $property->is_available,
            'unavailable_reason' => $property->unavailable_reason,
            'min_stay_days' => (int) $property->min_stay_days,
            'max_stay_days' => (int) $property->max_stay_days,
            'advance_booking_days' => (int) $property->advance_booking_days,
            'maintenance_days' => (int) $property->maintenance_days,
            'status' => $property->status,
            'images' => $property->images->map(fn (PropertyImage $img) => [
                'id' => $img->id,
                'file_path' => $img->file_path,
                'url' => $img->getUrl(),
                'sort_order' => (int) $img->sort_order,
            ])->values()->toArray(),
            'rates' => $property->rates->map(fn (PropertyRate $r) => [
                'label' => $r->label,
                'amount' => (float) $r->amount,
            ])->values()->toArray(),
            'blackouts' => $property->blackouts->map(fn (PropertyBlackout $b) => $this->formatBlackout($b))
                ->values()
                ->toArray(),
            'created_by' => $property->creator?->full_name,
            'updated_by' => $property->updater?->full_name,
            'created_at' => $property->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $property->updated_at?->format('Y-m-d H:i:s'),
        ];
    }

    private function formatBlackout(PropertyBlackout $blackout): array
    {
        return [
            'id' => $blackout->id,
            'property_id' => (int) $blackout->property_id,
            'start_date' => $blackout->start_date?->format('Y-m-d'),
            'end_date' => $blackout->end_date?->format('Y-m-d'),
            'reason' => $blackout->reason,
            'created_at' => $blackout->created_at?->format('Y-m-d H:i:s'),
        ];
    }

    private function deleteImageFile(string $filePath): void
    {
        $uploadRoot = realpath($this->basePath . '/pub/properties');
        $candidate = realpath($this->basePath . $filePath);

        if (!$uploadRoot || !$candidate || !is_file($candidate)) {
            return;
        }

        if (!str_starts_with($candidate, $uploadRoot . DIRECTORY_SEPARATOR)) {
            return;
        }

        @unlink($candidate);
    }

    private function generateUniqueSlug(string $title): string
    {
        $base = $this->slugify($title);
        if ($base === '') {
            $base = 'property';
        }

        $slug = $base;
        $counter = 2;
        while (Property::where('slug', $slug)->exists()) {
            $slug = $base . '-' . $counter;
            $counter++;
        }

        return $slug;
    }

    private function slugify(string $value): string
    {
        $slug = strtolower(trim($value));
        $slug = (string) preg_replace('/[^a-z0-9]+/', '-', $slug);

        return trim($slug, '-');
    }

    /**
     * @return list<string>
     */
    private function normalizeAmenities($raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $items = is_array($decoded) ? $decoded : explode(',', $raw);
        } elseif (is_array($raw)) {
            $items = $raw;
        } else {
            return [];
        }

        $clean = [];
        foreach ($items as $item) {
            $val = trim((string) $item);
            if ($val !== '' && !in_array($val, $clean, true)) {
                $clean[] = $val;
            }
        }

        return $clean;
    }

    private function parseIntField($value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        if (is_float($value) && (float) (int) $value === $value) {
            return (int) $value;
        }

        return null;
    }

    private function toBool($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
    }

    private function json(Response $response, array $payload, int $status = 200): Response
    {
        $response->getBody()->write((string) json_encode($payload));

        return $response->withStatus($status)->withHeader('Content-Type', 'application/json');
    }
}
