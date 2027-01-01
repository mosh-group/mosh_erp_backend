<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
abstract class DataRecord extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected function casts(): array { return ['data' => 'array','version' => 'integer']; }
    public function document(): array {
        $data = $this->data ?? [];
        // Older sales documents saved only the display name in JSON. The existing
        // foreign key remains authoritative after a rename or reuse of that name.
        if (($this instanceof Quotation || $this instanceof ServiceContract) && filled($this->customer_id)) {
            $data['customerId'] = (string) $this->customer_id;
        }
        return array_merge($data, ['id' => $data['id'] ?? $this->id, '_version' => $this->version]);
    }
}
