<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class PosImsSubmission extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['agent_claim'];
    protected $casts = ['snapshot'=>'encrypted:array','payload'=>'encrypted:array','attempts'=>'encrypted:array','attempted_at'=>'datetime'];

    public function recoveryEvidence(): string
    {
        if (is_string($this->fiscal_number) && trim($this->fiscal_number) !== '') {
            return match ($this->state) {
                'accepted' => 'fiscal_accepted',
                'local_accepted' => 'local_accepted',
                default => 'contacted_or_unknown',
            };
        }
        if ($this->state !== 'queued_agent' || $this->connection_mode !== 'fiscal_device'
            || $this->agent_claim !== null || $this->device_uid !== null) {
            return 'contacted_or_unknown';
        }

        // An ordinary enqueue sets attempted_at too. Only a single positively
        // identified enqueue of this unchanged payload counts as never claimed.
        $attempts = $this->attempts;
        $attempt = is_array($attempts) && array_is_list($attempts) && count($attempts) === 1 ? $attempts[0] : null;
        $hash = $this->payload_hash;
        if (!is_array($attempt) || ($attempt['state'] ?? null) !== 'queued_agent'
            || ($attempt['environment'] ?? null) !== $this->environment
            || array_diff(array_keys($attempt), ['actor_id', 'at', 'state', 'environment', 'hash', 'payload']) !== []
            || !is_string($hash) || !preg_match('/\\A[a-f0-9]{64}\\z/', $hash)
            || ($attempt['hash'] ?? null) !== $hash
            || !is_array($this->payload) || ($attempt['payload'] ?? null) !== $this->payload) {
            return 'contacted_or_unknown';
        }

        return 'never_claimed';
    }
}
