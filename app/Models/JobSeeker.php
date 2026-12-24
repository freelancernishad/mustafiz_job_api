<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Carbon\Carbon;

class JobSeeker extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'user_id', 'member_id', 'id_no', 'phone_number',
        'location', 'post_code', 'city', 'country', 'join_date', 'resume','description',
        'language', 'skills', 'certificate', 'education', 'employment_history','on_call_status',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'language' => 'array',
        'skills' => 'array',
        'certificate' => 'array',
        'education' => 'array',
        'employment_history' => 'array',
    ];

    protected $appends = [
        'average_review_rating',
        'review_summary',
        'total_reviews',
        'approved_job_category',
        'last_review',
        'name',
        'email', // <-- Add this
    ];

    protected $with = [
        // 'appliedJobs',

    ];




    public function getNameAttribute()
    {
        return $this->user->name ?? null;
    }

    public function getEmailAttribute()
    {
        return $this->user->email ?? null;
    }


    public function user()
    {
        return $this->belongsTo(User::class);
    }


    public function appliedJobs()
    {
        return $this->hasMany(AppliedJob::class)
            ->where('status', 'pending')
            ->where('job_type', 'hiring_request_apply')
            ->select(['id', 'category', 'area','job_seeker_id']);
    }




    public function approvedJobCategories()
    {
        return $this->hasMany(AppliedJob::class)
            ->where('status', 'approved')
            ->select(['id', 'category', 'area']);
    }




    public function waitingList()
    {
        return $this->hasMany(AppliedJob::class)
            ->where('status', 'approved')
            ->where('job_type', 'waiting_list')
            ->select(['id', 'category', 'area']);
    }




    public function reviews()
    {
        return $this->hasMany(Review::class, 'job_seeker_id');
    }

    public function getApprovedJobCategoryAttribute()
    {
        return $this->approvedJobCategories
            ->pluck('category')
            ->unique()
            ->values()
            ->toArray();
    }


    public function getAverageReviewRatingAttribute()
    {
        return round($this->relationLoaded('reviews') ? ($this->reviews->avg('rating') ?? 0) : ($this->reviews()->avg('rating') ?? 0), 1);
    }

    public function getReviewSummaryAttribute()
    {
        return $this->reviews()
            ->selectRaw('rating, COUNT(*) as count')
            ->groupBy('rating')
            ->pluck('count', 'rating')
            ->union([1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0])
            ->toArray();
    }

    public function getTotalReviewsAttribute()
    {
        return $this->relationLoaded('reviews') ? $this->reviews->count() : $this->reviews()->count();
    }

    public function getLastReviewAttribute()
    {
        $review = $this->reviews()->latest()->first();
        if (!$review) return null;

        return [
            'reviewer_name' => $review->reviewer_name,
            'title' => $review->title,
            'comment' => $review->comment,
            'created_at' => Carbon::parse($review->created_at)->diffForHumans()
        ];
    }



    /** Personal files: signed on read (when private), plain path on write. */
    public function getResumeAttribute($value)
    {
        return documentUrl($value);
    }

    public function setResumeAttribute($value): void
    {
        $this->attributes['resume'] = documentForStorage($value);
    }

    public function getCertificateAttribute($value)
    {
        return $this->mapCertificateFiles(is_string($value) ? json_decode($value, true) : $value, 'documentUrl');
    }

    public function setCertificateAttribute($value): void
    {
        $value = $this->mapCertificateFiles($value, 'documentForStorage');
        $this->attributes['certificate'] = $value === null ? null : json_encode($value);
    }

    private function mapCertificateFiles($items, callable $change)
    {
        if (!is_array($items)) {
            return $items;
        }
        return array_map(function ($item) use ($change) {
            if (is_array($item) && is_string($item['file'] ?? null)) {
                $item['file'] = $change($item['file']);
            }
            return $item;
        }, $items);
    }

    public function saveResume($file)
    {
        $filePath = uploadFileToS3($file, 'resumes/' . $this->member_id);
        return tap($this)->update(['resume' => $filePath])->resume;
    }

    // protected static function boot()
    // {
    //     parent::boot();
    //     static::creating(fn($jobSeeker) => $jobSeeker->fill([
    //         'member_id' => static::generateUniqueMemberId()
    //     ]));



    // }


    protected static function boot()
    {
        parent::boot();

        static::creating(function ($jobSeeker) {
            // Generate unique member ID
            $jobSeeker->member_id = static::generateUniqueMemberId();

            // Set join_date to current date if not already set
            if (empty($jobSeeker->join_date)) {
                $jobSeeker->join_date = now()->toDateString();
            }
        });
    }


    protected static function generateUniqueMemberId(): int
    {
        do {
            $memberId = random_int(100000, 999999);
        } while (static::where('member_id', $memberId)->exists());
        return $memberId;
    }

    public function getJWTIdentifier()
    {
        return $this->getKey();
    }



public function HiringRequests()
{
    return $this->belongsToMany(HiringRequest::class, 'hiring_request_job_seeker', 'job_seeker_id', 'hiring_request_id')
        ->withPivot('hourly_rate', 'total_hours', 'total_amount')
        ->wherePivot('status', 'assigned') // <-- filter only assigned
        ->withTimestamps();
}






    // Applied jobs of type 'waiting_list'
    public function waitingLists()
    {
        return $this->hasMany(AppliedJob::class, 'job_seeker_id')
            ->where('job_type', 'waiting_list');
    }

    // Applied jobs of type 'hiring_request_apply'
    public function jobApplications()
    {
        return $this->hasMany(AppliedJob::class, 'job_seeker_id')
            ->where('job_type', 'hiring_request_apply');
    }

    // Applied jobs of type 'regular_job_apply'
    public function regularAppliedJobs()
    {
        return $this->hasMany(AppliedJob::class, 'job_seeker_id')
            ->where('job_type', 'regular_job_apply');
    }










}
