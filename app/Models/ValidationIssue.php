<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 */
#[Table(name: 'validation_issues')]
#[WithoutTimestamps]
final class ValidationIssue extends Model
{
}
