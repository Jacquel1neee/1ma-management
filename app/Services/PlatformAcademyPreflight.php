<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PlatformAcademyPreflight
{
    public function __construct(
        private PlatformContext $context,
        private PlatformDeveloperAuthorization $authorization
    ) {}

    public function authorize(Request $request): User
    {
        abort_unless(
            config('provisioning.enabled', false) === true,
            404
        );

        abort_unless(
            $request === app('request')
            && $request->hasSession()
            && $request->user() instanceof User
            && $request->attributes->get('platform_active') === true,
            403
        );

        $actor = User::query()
            ->find($request->user()->getKey());

        abort_unless(
            $actor
            && $this->authorization->eligible($actor)
            && $this->context->resolve(
                $actor,
                $request->session()
            ),
            403
        );

        $authorized = config(
            'provisioning.authorized_user_ids',
            []
        );

        abort_unless(
            is_array($authorized)
            && in_array(
                (int) $actor->getKey(),
                $authorized,
                true
            ),
            403
        );

        return $actor;
    }

    public function check(
        Request $request,
        array $input
    ): array {
        $this->authorize($request);

        $allowed = [
            'name',
            'slug',
            'student_code_prefix',
            'owner_email',
        ];

        if (array_diff(array_keys($input), $allowed)) {
            throw ValidationException::withMessages([
                'academy' => 'Unexpected academy fields.',
            ]);
        }

        foreach ($allowed as $key) {
            if (isset($input[$key]) && is_string($input[$key])) {
                $input[$key] = trim($input[$key]);
            }
        }

        $data = Validator::make($input, [
            'name' => [
                'required',
                'string',
                'min:2',
                'max:150',
                'not_regex:/[\x00-\x1F\x7F<>]/u',
            ],

            'slug' => [
                'required',
                'string',
                'min:3',
                'max:60',
                'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/',
                Rule::notIn(
                    config('provisioning.reserved_slugs', [])
                ),
            ],

            'student_code_prefix' => [
                'required',
                'string',
                'min:2',
                'max:15',
                'regex:/\A[A-Z0-9]+\z/',
            ],

            'owner_email' => [
                'required',
                'string',
                'email:rfc',
                'max:254',
            ],
        ])->validate();

        abort_unless(
            Schema::hasTable('organizations')
            && Schema::hasTable('student_prefix_registry')
            && Schema::hasColumn(
                'student_prefix_registry',
                'prefix'
            ),
            503
        );

        $errors = [];

        if (
            DB::table('organizations')
                ->where('slug', $data['slug'])
                ->exists()
        ) {
            $errors['slug'] = [
                'This academy address is unavailable.',
            ];
        }

        $prefix = $data['student_code_prefix'];

        $currentPrefix = DB::table('organizations')
            ->where('student_code_prefix', $prefix)
            ->exists();

        $historicalPrefix = DB::table(
            'student_prefix_registry'
        )
            ->where('prefix', $prefix)
            ->exists();

        if ($currentPrefix || $historicalPrefix) {
            $errors['student_code_prefix'] = [
                'This student prefix is unavailable.',
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'name' => $data['name'],
            'slug' => $data['slug'],
            'student_code_prefix' => $prefix,
            'owner_email' => $data['owner_email'],
            'timezone' => config('provisioning.default_timezone'),
            'currency' => config('provisioning.default_currency'),
            'locale' => config('provisioning.default_locale'),
        ];
    }
}
