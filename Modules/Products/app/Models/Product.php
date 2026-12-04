<?php

namespace Modules\Products\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Categories\Models\Category;
use Modules\Faq\Models\Faq;

class Product extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_type_id',
        'parent_id',
        'product_kind', // simple, parent, child
        'child_type', // online, in_person, recorded (فقط برای فرزندان)
        'title',
        'description',
        'main_image',
        'meta_title',
        'meta_description',
        'status',
        'price',
        'final_price',
        'discount_value',
        'discount_type',
        'is_free',
        'video',
        // فیلدهای جدید برای فرزندان
        'child_price',
        'child_discount_price',
        'child_description',
        'child_meta_title',
        'child_meta_description',
        'child_thumbnail',
        'is_child_free',
        'child_discount_value',
        'child_discount_type',
        'meeting_link',
        'location',
        'max_attendees',
        'sold_count',
        'sku',
        'stock',
        'start_date',
        'end_date',
        'registration_deadline',
        'is_variation_active',
        'show_in_front',
        'sort_order',
        'display_order',
        'child_coupon_code',
        // فیلدهای تکمیلی و کتاب
        'slug',
        'video_title',
        'video_summary',
        'prerequisite_title',
        'prerequisite_summary',
        'prerequisites',
        'suitable_for',
        'changes_after_course_title',
        'changes_after_course_summary',
        'changes_after_course',
        'course_files_summary',
        'course_philosophy',
        'book_meta',
    ];

    protected $casts = [
        'is_free' => 'boolean',
        'is_child_free' => 'boolean',
        'price' => 'integer',
        'final_price' => 'integer',
        'discount_value' => 'integer',
        'child_price' => 'integer',
        'child_discount_price' => 'integer',
        'child_discount_value' => 'integer',
        'sold_count' => 'integer',
        'stock' => 'integer',
        'max_attendees' => 'integer',
        'is_variation_active' => 'boolean',
        'show_in_front' => 'boolean',
        'start_date' => 'datetime',
        'end_date' => 'datetime',
        'registration_deadline' => 'datetime',
        'book_meta' => 'array',
    ];

    // ========== روابط ==========

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Product::class, 'parent_id')
            ->where('product_kind', 'child')
            ->orderBy('sort_order');
    }

    public function activeChildren(): HasMany
    {
        return $this->children()->where('is_variation_active', true);
    }

    public function scopeParents($query)
    {
        return $query->where('product_kind', 'parent');
    }

    public function scopeSimple($query)
    {
        return $query->where('product_kind', 'simple');
    }

    public function scopeChildren($query)
    {
        return $query->where('product_kind', 'child');
    }

    public function faqs()
    {
        return $this->belongsToMany(Faq::class, 'faq_product')
            ->withPivot('sort_order')
            ->withTimestamps()
            ->orderBy('faq_product.sort_order');
    }

    public function activeFaqs()
    {
        return $this->faqs()->where('faqs.is_active', true);
    }

    // ========== روابط موجود ==========

    public function productType()
    {
        return $this->belongsTo(ProductType::class, 'product_type_id');
    }

    public function files(): HasMany
    {
        return $this->hasMany(ProductFile::class)->orderBy('sort_order');
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'category_product');
    }

    public function attributeValues(): HasMany
    {
        return $this->hasMany(ProductAttributeValue::class);
    }

    // ========== Scopes ==========

    public function scopePublished($query)
    {
        return $query->where('status', 'published');
    }

    // ========== Helpers ==========

    public function isParent(): bool
    {
        return $this->product_kind === 'parent';
    }

    public function isChild(): bool
    {
        return $this->product_kind === 'child';
    }

    public function isSimple(): bool
    {
        return $this->product_kind === 'simple';
    }

    public function isFree(): bool
    {
        return $this->is_free || (int) $this->price === 0;
    }

    public function isFileFree(ProductFile $file): bool
    {
        return $this->isFree() || $file->is_free;
    }

    public function getPriceForChild(): int
    {
        return $this->child_discount_price ?? $this->child_price ?? 0;
    }

    public function getChildTypeLabelAttribute(): string
    {
        $labels = [
            'online' => 'آنلاین',
            'in_person' => 'حضوری',
            'recorded' => 'ضبط شده',
        ];
        return $labels[$this->child_type] ?? $this->child_type;
    }

    public function getAvailableStockAttribute(): ?int
    {
        if (!$this->isChild()) {
            return null;
        }

        if ($this->child_type === 'in_person') {
            return $this->max_attendees - $this->sold_count;
        }

        return $this->stock;
    }

    public function isOutOfStock(): bool
    {
        if (!$this->isChild()) {
            return false;
        }

        if ($this->child_type === 'in_person') {
            return $this->sold_count >= $this->max_attendees;
        }

        return $this->stock <= 0;
    }

    public function isEvent(): bool { if ($this->relationLoaded('productType') && $this->productType?->slug === 'webinar') { return true; } $meta = is_array($this->book_meta) ? $this->book_meta : []; return !empty($meta['event_format']) || !empty($this->start_date); }
    public function getRemainingCapacityAttribute(): ?int { if ($this->max_attendees === null || $this->max_attendees <= 0) { return null; } return max(0, (int) $this->max_attendees - (int) ($this->sold_count ?? 0)); }
    public function getIsSoldOutAttribute(): bool { if ($this->max_attendees !== null && $this->max_attendees > 0) { return (int) ($this->sold_count ?? 0) >= (int) $this->max_attendees; } return false; }
    public function getEventStatusAttribute(): string { $now = now(); if ($this->end_date && $now->gt($this->end_date)) { return 'ended'; } if ($this->start_date && $now->gte($this->start_date) && (!$this->end_date || $now->lte($this->end_date))) { return 'live'; } if ($this->is_sold_out) { return 'sold_out'; } if ($this->registration_deadline && $now->gt($this->registration_deadline)) { return 'closed'; } return 'upcoming'; }
}