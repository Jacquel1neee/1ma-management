<div class="academy-form-grid">
    <label class="academy-field">
        <span data-en="Relationship"
              data-zh="关系">Relationship</span>

        <select name="relationship" required>
            @foreach([
                'father'=>'父亲',
                'mother'=>'母亲',
                'grandfather'=>'祖父／外祖父',
                'grandmother'=>'祖母／外祖母',
                'guardian'=>'监护人',
                'other'=>'其他',
            ] as $key => $zh)
                <option value="{{ $key }}"
                        @selected($relationship === $key)
                        data-en="{{ ucfirst($key) }}"
                        data-zh="{{ $zh }}">{{ ucfirst($key) }}</option>
            @endforeach
        </select>
    </label>
</div>

<div class="family-checks">
    <label class="family-check">
        <input type="checkbox"
               name="is_primary_contact"
               value="1" @checked($primary)>
        <span data-en="Primary Contact"
              data-zh="主要联系人">Primary Contact</span>
    </label>

    <label class="family-check">
        <input type="checkbox"
               name="is_emergency_contact"
               value="1" @checked($emergency)>
        <span data-en="Emergency Contact"
              data-zh="紧急联系人">Emergency Contact</span>
    </label>
</div>
