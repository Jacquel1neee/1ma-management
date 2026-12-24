@if(config('organization.authorization_enabled', false))
    <input type="hidden"
           name="organization_id"
           value="{{ request()->attributes->get('organization_id') }}">
@endif
