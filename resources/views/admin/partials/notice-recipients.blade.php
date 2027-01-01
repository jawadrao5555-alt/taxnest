<div>
    <label for="{{ $prefix }}RecipientRole">POS recipients</label>
    <select id="{{ $prefix }}RecipientRole" name="recipient_role" required>
        <option value="eligible">All existing eligible users</option>
        <option value="company_admin" @selected($prefix === 'add' && old('recipient_role') === 'company_admin')>Company Admin only</option>
    </select>
    <label for="{{ $prefix }}WindowsChannel">PRA Windows Agent</label>
    <select id="{{ $prefix }}WindowsChannel" name="windows_channel" required>
        <option value="any">All platforms</option>
        <option value="modern" @selected($prefix === 'add' && old('windows_channel') === 'modern')>Modern 64-bit (1.13.x)</option>
        <option value="legacy" @selected($prefix === 'add' && old('windows_channel') === 'legacy')>Legacy 32-bit (7.x)</option>
    </select>
    <p class="text-xs">Windows filters require PRA alone, an enrolled session and a matching Agent heartbeat within two minutes. These are build channels, not OS detection. In mixed shops only matching counters qualify. Reads remain per user. For DI keep both defaults.</p>
</div>
