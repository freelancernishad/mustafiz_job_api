<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class AppliedJob extends Model
{
    use HasFactory;

    protected $fillable = [
        'name', 'phone', 'email', 'date_of_birth', 'country', 'city',
        'post_code', 'address', 'interest_file', 'area', 'category', 'job_seeker_id',
        'status', 'review_comments', 'admin_id', 'unique_job_apply_id', 'job_category_id','post_job_id',
        'describe_yourself', 'resume', 'cover_letter', 'experience',
        'preferred_contact_method', 'on_call_status','job_type','certificate'

    ];

    protected $hidden = [
        'unique_job_apply_id',
        // 'job_seeker_id'
    ];

    // Ensure 'area' is cast to array when accessed
    protected $casts = [
        'area' => 'array',
        'certificate' => 'array',
    ];


    // Automatically generate a unique job apply ID on creation
    protected static function booted()
    {
        static::creating(function ($appliedJob) {
            $appliedJob->unique_job_apply_id = 'JOB-' . strtoupper(Str::random(10)) . '-' . time();
        });
    }

    // Job Seeker relationship
    public function jobSeeker()
    {
        return $this->belongsTo(JobSeeker::class, 'job_seeker_id');
    }

    // Admin relationship
    public function admin()
    {
        return $this->belongsTo(Admin::class, 'admin_id');
    }

    // Relationship with JobCategory
    public function jobCategory()
    {
        return $this->belongsTo(JobCategory::class, 'job_category_id');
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

    public function getInterestFileAttribute($value)
    {
        return documentUrl($value);
    }



    public function postJob()
    {
        return $this->belongsTo(PostJob::class, 'post_job_id')->withDefault([
            'id' => null,
            'hiring_request_id' => null,
            'title' => 'N/A',
            'category' => 'N/A',
            'model' => 'N/A',
            'experience' => null,
            'salary_type' => 'N/A',
            'min_salary' => '0.00',
            'max_salary' => '0.00',
            'location' => 'Not specified',
            'description' => 'No job details available.',
            'status' => 'unknown',
            'created_at' => null,
            'updated_at' => null,
            'total_applicant' => 0,
        ]);
    }

}
