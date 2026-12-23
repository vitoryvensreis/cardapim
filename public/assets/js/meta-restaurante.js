(() => {
    'use strict';
    const form = document.querySelector('[data-meta-signup]');
    if (!form) return;
    const button = form.querySelector('[data-meta-connect]');
    const feedback = form.querySelector('[data-meta-feedback]');
    // A loja pode manter o número no aplicativo WhatsApp Business? (ligado pela administração)
    const aplicativo = form.dataset.aplicativo === '1';
    let running = false, code = '', assets = null, timeout;
    const allowed = new Set(['https://www.facebook.com', 'https://web.facebook.com', 'https://facebook.com']);
    const reset = (message) => {
        running = false; code = ''; assets = null; clearTimeout(timeout);
        button.disabled = !window.FB; feedback.textContent = message;
    };
    const finish = () => {
        if (!running || !code || !assets) return;
        running = false; clearTimeout(timeout);
        form.elements.code.value = code;
        form.elements.waba_id.value = assets.waba;
        form.elements.phone_id.value = assets.phone;
        form.elements.aplicativo.value = assets.aplicativo ? '1' : '';
        code = ''; assets = null;
        feedback.textContent = 'Validando autorização com a Meta…';
        HTMLFormElement.prototype.submit.call(form);
    };
    window.addEventListener('message', (event) => {
        if (!running || !allowed.has(event.origin)) return;
        let data;
        try { data = typeof event.data === 'string' ? JSON.parse(event.data) : event.data; } catch { return; }
        if (data?.type !== 'WA_EMBEDDED_SIGNUP') return;
        if (data.event === 'CANCEL' || data.event === 'ERROR') {
            reset('Conexão não concluída. Tente novamente.'); return;
        }
        const noAplicativo = data.event === 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING' || data.data?.is_on_biz_app === true;
        if (data.event !== 'FINISH' && !noAplicativo) return;
        if (noAplicativo && !aplicativo) {
            reset('A conexão de número em uso no WhatsApp Business ainda não está disponível.'); return;
        }
        const d = data.data;
        const ids = d?.messaging_account_ids;
        const waba = Array.isArray(ids) && ids.length === 1 ? ids[0] : (!ids ? d?.waba_id : '');
        const phone = noAplicativo ? '' : d?.phone_number_id;
        if (typeof waba !== 'string' || typeof phone !== 'string' ||
            !/^[0-9]{5,32}$/.test(waba) || (!noAplicativo && !/^[0-9]{5,32}$/.test(phone))) {
            reset('Selecione uma conta e um número novos e verificados.'); return;
        }
        assets = {waba, phone, aplicativo: noAplicativo}; finish();
    });
    window.fbAsyncInit = () => {
        window.FB.init({appId: form.dataset.appId, version: 'v27.0', cookie: false, xfbml: false, autoLogAppEvents: false});
        button.disabled = false; feedback.textContent = 'Pronto para conectar.';
    };
    button.addEventListener('click', () => {
        if (running || !window.FB) return;
        running = true; button.disabled = true; feedback.textContent = 'Conclua a autorização na janela da Meta.';
        timeout = setTimeout(() => reset('Conexão expirada. Tente novamente.'), 600000);
        try {
            window.FB.login(response => {
                if (!running) return;
                if (!response?.authResponse?.code) {
                    reset('A autorização não foi concluída.'); return;
                }
                code = response.authResponse.code;
                clearTimeout(timeout);
                timeout = setTimeout(() => reset('Dados da conta não recebidos. Tente novamente.'), 15000);
                finish();
            }, {config_id: form.dataset.configId, response_type: 'code', override_default_response_type: true,
                extras: {version: 'v5', features: [{name: 'whatsapp_business_app_onboarding', enabled: aplicativo}]}});
        } catch { reset('Não foi possível abrir a Meta. Verifique os pop-ups.'); }
    });
    const sdk = document.createElement('script');
    sdk.src = 'https://connect.facebook.net/pt_BR/sdk.js';
    sdk.async = true; sdk.crossOrigin = 'anonymous';
    sdk.onerror = () => reset('Não foi possível carregar a Meta. Confira sua conexão e as extensões do navegador.');
    document.head.append(sdk);
})();
