<x-mail::message>
# {{ __('Contact request') }}

**{{ __('From') }}:** {{ $name }} ({{ $email }})

---

{{ $message }}

---

{{ __('Replies go straight to the sender.') }}
</x-mail::message>
