<?php

namespace Modules\Employee\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row = this company has hidden that BUILT-IN document type (a key from
 * WorkerDocumentController's baseline list) from its workers. Like disabling
 * a CustomDocumentType it only stops new uploads and removes the type from
 * the worker's checklist — documents already uploaded are never touched, and
 * an admin still sees them.
 */
class DisabledDocumentType extends Model
{
    protected $table = 'disabled_document_types';

    protected $fillable = ['key'];
}
