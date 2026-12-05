<label for="timezone" class="form-label">Your time zone</label>
<select id="timezone" name="timezone" class="form-select mb-3" required>
    <option value="">Choose a time zone</option>
    @foreach (\DateTimeZone::listIdentifiers() as $identifier)
        <option value="{{ $identifier }}" @selected(old('timezone', $selected) === $identifier)>{{ $identifier }}</option>
    @endforeach
</select>
