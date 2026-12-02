import { renderQrSvg } from './lib/qrcode-svg';

function initQrContainers(): void {
	const containers = document.querySelectorAll< HTMLElement >( '[data-qr-url]' );
	containers.forEach( ( container ) => {
		const url = container.dataset.qrUrl ?? '';
		if ( ! url ) {
			return;
		}
		const label = container.dataset.qrLabel ?? 'QR Code EEA';
		try {
			const svgMarkup = renderQrSvg( url, label );
			const parser = new DOMParser();
			const doc = parser.parseFromString( svgMarkup, 'image/svg+xml' );
			const svgEl = doc.documentElement;
			if ( svgEl && svgEl.nodeName.toLowerCase() === 'svg' ) {
				container.replaceChildren( document.importNode( svgEl, true ) );
			}
		} catch ( error ) {
			container.textContent = url;
			void error;
		}
	} );
}

function initCopyButtons(): void {
	const buttons = document.querySelectorAll< HTMLButtonElement >( '[data-copy-target]' );
	buttons.forEach( ( button ) => {
		button.addEventListener( 'click', async () => {
			const targetId = button.dataset.copyTarget ?? '';
			const input = document.getElementById( targetId );
			if ( ! ( input instanceof HTMLInputElement ) ) {
				return;
			}
			try {
				await navigator.clipboard.writeText( input.value );
			} catch {
				input.select();
			}
			const originalLabel = button.textContent ?? '';
			const copiedLabel = button.dataset.copiedLabel ?? 'Copié !';
			button.textContent = copiedLabel;
			window.setTimeout( () => {
				button.textContent = originalLabel;
			}, 1800 );
		} );
	} );
}

function initPrintButtons(): void {
	const buttons = document.querySelectorAll< HTMLButtonElement >( '[data-print-qr]' );
	buttons.forEach( ( button ) => {
		button.addEventListener( 'click', () => {
			window.print();
		} );
	} );
}

function initConfirmForms(): void {
	const forms = document.querySelectorAll< HTMLFormElement >( 'form[data-confirm-message]' );
	forms.forEach( ( form ) => {
		form.addEventListener( 'submit', ( event ) => {
			const msg = form.dataset.confirmMessage ?? '';
			if ( msg && ! window.confirm( msg ) ) {
				event.preventDefault();
			}
		} );
	} );
}

document.addEventListener( 'DOMContentLoaded', () => {
	initQrContainers();
	initCopyButtons();
	initPrintButtons();
	initConfirmForms();
} );
