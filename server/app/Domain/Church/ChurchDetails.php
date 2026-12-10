<?php

namespace App\Domain\Church;

use App\Models\Church;
use App\Models\ChurchUnit;
use App\Models\User;
use App\Security\Authorizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZionEX\Platform\Audit\Recorder;

/** The church's own details and logo, which levels it uses, and the end of its first-run set-up. */
final class ChurchDetails
{
    public const FIELDS = ['name', 'short_name', 'code', 'address', 'phone', 'email', 'website', 'currency', 'timezone', 'uses_areas', 'uses_districts'];

    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    public function update(User $by, array $data): Church
    {
        $church = $this->church($by);
        $data = array_intersect_key($data, array_flip(self::FIELDS));
        foreach (['uses_areas' => 'area', 'uses_districts' => 'district'] as $flag => $level) {
            if (array_key_exists($flag, $data) && ! $data[$flag]
                && ChurchUnit::query()->where('church_id', $church->id)->where('level', $level)->where('is_active', true)->exists()) {
                throw new StructureException('The church still has open '.strtolower(config("zoe.levels.{$level}")).'s. Close them first.');
            }
        }
        if (array_key_exists('code', $data)) {
            // Numbers already given keep the code they were given with; member and case numbers show the new one.
            $data['code'] = strtoupper(trim((string) $data['code']));
            if (! preg_match('/^[A-Z0-9]{2,8}$/', $data['code'])) {
                throw new StructureException('The church code is 2 to 8 letters or digits, such as COP.');
            }
        }
        if (isset($data['currency'])) {
            $data['currency'] = strtoupper($data['currency']);
        }
        $church->fill($data);
        $saved = $this->recorder->save($by->actor(), $church, 'church.details_changed');
        Church::forgetCodes();

        return $saved;
    }

    /** PNG, JPEG or WebP up to 1 MB (no SVG: it can carry scripts). */
    public function setLogo(User $by, UploadedFile $file): Church
    {
        $church = $this->church($by);
        $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$file->getMimeType()] ?? null;
        if ($ext === null || $file->getSize() > 1024 * 1024 || @getimagesize($file->getRealPath()) === false) {
            throw new StructureException('Choose a PNG, JPEG or WebP picture of up to 1 MB.');
        }
        $old = $church->logo_path;
        $church->logo_path = $file->storeAs('church', 'logo-'.Str::uuid7().'.'.$ext, 'local');
        $saved = $this->recorder->save($by->actor(), $church, 'church.logo_changed');
        if ($old) {
            Storage::disk('local')->delete($old);
        }

        return $saved;
    }

    public function removeLogo(User $by): Church
    {
        $church = $this->church($by);
        $old = $church->logo_path;
        $church->logo_path = null;
        $saved = $this->recorder->save($by->actor(), $church, 'church.logo_removed');
        if ($old) {
            Storage::disk('local')->delete($old);
        }

        return $saved;
    }

    public function finishSetup(User $by): Church
    {
        $church = $this->church($by);
        if ($this->authz->rank($by) < 80) {
            throw new StructureException('Only the super admin or an owner finishes the set-up.');
        }
        $church->setup_completed_at = now();

        return $this->recorder->save($by->actor(), $church, 'church.setup_finished');
    }

    private function church(User $by): Church
    {
        if (! $this->authz->allows($by, 'church.manage')) {
            throw new StructureException('You may not change the church\'s details.');
        }

        return Church::query()->findOrFail($by->church_id);
    }
}
