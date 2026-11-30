@foreach ($roleGroups as $label => $groupRoles)
    <optgroup label="{{ $label }}">
        @foreach ($groupRoles as $role)
            <option value="{{ $role->id }}" data-description="{{ $role->description }}" @selected(old('role_id') === $role->id)>{{ $role->name }}</option>
        @endforeach
    </optgroup>
@endforeach
