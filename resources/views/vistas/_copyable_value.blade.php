<span class="break-words">{{ $value }}</span><span role="button" tabindex="0" class="ml-1 inline-flex shrink-0 cursor-pointer align-middle rounded p-1 text-slate-500 hover:bg-slate-200 hover:text-slate-800 focus:outline-none focus:ring-2 focus:ring-primary" data-copy-value="{{ $value }}" aria-label="Copiar {{ $label }}" title="Copiar {{ $label }}">
        <i data-lucide="copy" class="h-4 w-4" aria-hidden="true"></i>
    </span>
<span class="hidden ml-1 text-xs text-green-700" data-copy-feedback aria-live="polite"></span>

@once
    @push('scripts')
        <script>
            async function copyValueFromControl(control) {
                if (!control) return;

                const feedback = control.parentElement.querySelector('[data-copy-feedback]');
                let clipboardError = null;

                try {
                    if (navigator.clipboard && window.isSecureContext) {
                        try {
                            await navigator.clipboard.writeText(control.dataset.copyValue);
                        } catch (error) {
                            clipboardError = error;
                        }
                    }

                    if (clipboardError || !navigator.clipboard || !window.isSecureContext) {
                        const textarea = document.createElement('textarea');
                        textarea.value = control.dataset.copyValue;
                        textarea.setAttribute('readonly', '');
                        textarea.style.position = 'fixed';
                        textarea.style.opacity = '0';
                        document.body.appendChild(textarea);
                        textarea.select();

                        let copied = false;
                        try {
                            copied = document.execCommand('copy');
                        } finally {
                            textarea.remove();
                        }

                        if (!copied) {
                            throw clipboardError || new Error('No se pudo copiar el valor.');
                        }
                    }

                    if (feedback) {
                        feedback.textContent = 'Copiado';
                        feedback.classList.remove('hidden');
                        feedback.classList.remove('text-red-700');
                        feedback.classList.add('text-green-700');
                        window.setTimeout(() => {
                            feedback.textContent = '';
                            feedback.classList.add('hidden');
                        }, 2000);
                    }
                } catch (error) {
                    console.error('No se pudo copiar el valor.', error);
                    if (feedback) {
                        feedback.textContent = 'No se pudo copiar';
                        feedback.classList.remove('hidden');
                        feedback.classList.remove('text-green-700');
                        feedback.classList.add('text-red-700');
                    }
                }
            }

            document.addEventListener('click', function (event) {
                const control = event.target instanceof Element
                    ? event.target.closest('[data-copy-value]')
                    : null;
                if (control) copyValueFromControl(control);
            });

            document.addEventListener('keydown', function (event) {
                if (event.key !== 'Enter' && event.key !== ' ') return;

                const control = event.target instanceof Element
                    ? event.target.closest('[data-copy-value]')
                    : null;
                if (!control) return;

                event.preventDefault();
                copyValueFromControl(control);
            });
        </script>
    @endpush
@endonce
