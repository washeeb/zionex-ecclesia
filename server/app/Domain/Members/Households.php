<?php

namespace App\Domain\Members;

use App\Models\Household;
use App\Models\User;
use App\Security\Authorizer;
use ZionEX\Platform\Audit\Recorder;

/** Households: a name, a shared address and phone, at one assembly. People join and leave from their own record. */
final class Households
{
    public function __construct(private readonly Recorder $recorder, private readonly Authorizer $authz) {}

    public function update(User $by, Household $household, string $name, ?string $address, ?string $phone): Household
    {
        if ($household->church_id !== $by->church_id || ! $this->authz->allows($by, 'members.manage', $household->unit)) {
            throw new MemberException('You may not do that here.');
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 150) {
            throw new MemberException('Give the household a name of up to 150 characters.');
        }
        $household->fill(['name' => $name, 'address' => self::text($address, 500), 'phone' => self::text($phone, 30)]);

        return $this->recorder->save($by->actor(), $household, 'household.updated');
    }

    private static function text(?string $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
