import { describe, it, expect } from 'vitest';
import { renderQrSvg } from '../../src/ts/lib/qrcode-svg';

describe( 'Offline Admin SVG QR Code Generator', () => {
	it( 'renders valid vector SVG markup without inline style attributes', () => {
		const svg = renderQrSvg( 'https://club-echecs.fr/eea/', 'QR Code EEA' );

		expect( svg ).toMatch( /^<svg\s/ );
		expect( svg ).toContain( 'viewBox="0 0 ' );
		expect( svg ).toContain( 'aria-label="QR Code EEA"' );
		expect( svg ).toContain( '<path d="M' );
		expect( svg ).not.toContain( 'style=' );
	} );

	it( 'produces deterministic output and scales version for longer URLs', () => {
		const shortUrl = 'https://a.fr/eea/';
		const longUrl = 'https://sous-domaine-tres-long.club-echecs-exemple.fr/espace-apprentissage/eea/?club=tournoi';

		const svgShortA = renderQrSvg( shortUrl );
		const svgShortB = renderQrSvg( shortUrl );
		const svgLong = renderQrSvg( longUrl );

		expect( svgShortA ).toBe( svgShortB );

		const matchShort = svgShortA.match( /viewBox="0 0 (\d+) \d+"/ );
		const matchLong = svgLong.match( /viewBox="0 0 (\d+) \d+"/ );

		expect( Number( matchShort?.[ 1 ] ?? 0 ) ).toBeGreaterThanOrEqual( 29 );
		expect( Number( matchLong?.[ 1 ] ?? 0 ) ).toBeGreaterThan( Number( matchShort?.[ 1 ] ?? 0 ) );
	} );

	it( 'escapes XML special characters in aria-label', () => {
		const svg = renderQrSvg( 'https://example.com/eea/', 'QR "Club" & <EEA>' );
		expect( svg ).toContain( 'aria-label="QR &quot;Club&quot; &amp; &lt;EEA&gt;"' );
	} );
} );
