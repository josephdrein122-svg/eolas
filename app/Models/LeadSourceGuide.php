<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrand;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['brand_id', 'source', 'ogi_code', 'agent_note', 'guidance', 'review_status', 'source_key'])]
class LeadSourceGuide extends Model
{
    use BelongsToBrand, HasUlids;
}
