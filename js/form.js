(function () {
    'use strict';

    const texts = window.qrdfTexts;
    const SPECIAL = { '–': '-', '—': '-', '‑': '-', '„': '"', '“': '"', '”': '"', '‚': "'", '‘': "'", '’': "'", '…': '...', 'ł': 'l', 'Ł': 'L', 'đ': 'd', 'Đ': 'D', 'ø': 'o', 'Ø': 'O', 'ß': 'ss', 'æ': 'ae', 'Æ': 'AE' };

    // Jen ASCII: u jiných znaků přidá qrcode.js na začátek kódu BOM a platba pak nezačíná "SPD".
    function toAscii(str) {
        return str.normalize('NFD').replace(/[̀-ͯ]/g, '')
            .replace(/[^\x20-\x7e]/g, (c) => SPECIAL[c] || (/\s/.test(c) ? ' ' : ''))
            .replace(/\*/g, '').replace(/\s+/g, ' ').trim();
    }

    // Řetězec ve formátu České QR platby (SPD 1.0)
    function buildSPD(iban, amount, message) {
        const parts = ['SPD', '1.0', 'ACC:' + iban, 'AM:' + amount.toFixed(2), 'CC:CZK'];
        if (message) parts.push('MSG:' + message.replace(/%/g, '%25'));
        return parts.join('*');
    }

    function element(tag, className, text) {
        const el = document.createElement(tag);
        if (className) el.className = className;
        if (text) el.textContent = text;
        return el;
    }

    function init(root) {
        const accounts = JSON.parse(root.dataset.accounts);
        const form = root.querySelector('.qrdf-form');
        const accountSelect = root.querySelector('.qrdf-account');
        const noteSelect = root.querySelector('.qrdf-note');
        const output = root.querySelector('.qrdf-output');

        function updateNotes() {
            const account = accounts[accountSelect.value];
            if (!account) return;
            noteSelect.replaceChildren(...account.notes.map((note) => {
                const option = element('option', '', note.replace(/\s*\{\{(?:name|jmeno)\}\}\s*/gi, ' ').trim() || note);
                option.value = note;
                return option;
            }));
            noteSelect.disabled = noteSelect.hidden = !account.notes.length;
        }
        accountSelect.addEventListener('change', updateNotes);
        updateNotes();

        form.addEventListener('submit', (e) => {
            e.preventDefault();
            const account = accounts[accountSelect.value];
            const name = root.querySelector('.qrdf-name').value.trim();
            const amount = Number(root.querySelector('.qrdf-amount').value);
            if (!account || !name || !(amount > 0)) return;

            const template = account.notes.length ? noteSelect.value : '{{name}}';
            const message = toAscii(template.replace(/\{\{(?:name|jmeno)\}\}/gi, () => name)).substring(0, 60).trim();

            const wrap = element('div', 'qrdf-platba-wrap');
            const box = element('div', 'qrdf-platba-box');
            const bottom = element('div', 'qrdf-platba-bottom');
            bottom.append(element('span', 'qrdf-platba-corner-left'), element('span', 'qrdf-platba-label', 'QR Platba'), element('span', 'qrdf-platba-corner-right'));
            wrap.append(box, bottom);

            try {
                new QRCode(box, { text: buildSPD(account.iban, amount, message), width: 256, height: 256, colorDark: '#000000', colorLight: '#ffffff', correctLevel: QRCode.CorrectLevel.M });
            } catch (err) {
                output.replaceChildren(element('p', '', texts.error));
                return;
            }
            const heading = element('p');
            heading.append(element('strong', '', texts.scan));
            output.replaceChildren(heading, wrap);
            if (message) output.append(element('p', '', texts.message + ' ' + message));
        });
    }

    document.querySelectorAll('.qrdf').forEach(init);
})();
