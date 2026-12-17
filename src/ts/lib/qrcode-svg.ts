/* eslint-disable no-bitwise -- GF(256) Reed-Solomon, BCH format/version codes, and bit-packing require bitwise operations. */
/**
 * Minimal, dependency-free ISO/IEC 18004 QR Code SVG generator (Byte mode, ECC Level M, Versions 1..10).
 * Generates clean vector SVG with zero inline style attributes.
 */

// ECC Level M total data codewords and EC block layout per version (1..10).
// [totalCodewords, ecCodewordsPerBlock, group1Blocks, group1DataCw, group2Blocks, group2DataCw]
const VERSION_TABLE: ReadonlyArray<
	readonly [ number, number, number, number, number, number ]
> = [
	[ 0, 0, 0, 0, 0, 0 ], // 0 unused
	[ 26, 10, 1, 16, 0, 0 ], // V1 (21x21)
	[ 44, 16, 1, 28, 0, 0 ], // V2 (25x25)
	[ 70, 26, 1, 44, 0, 0 ], // V3 (29x29)
	[ 100, 18, 2, 32, 0, 0 ], // V4 (33x33)
	[ 134, 24, 2, 43, 0, 0 ], // V5 (37x37)
	[ 172, 16, 4, 27, 0, 0 ], // V6 (41x41)
	[ 196, 18, 4, 31, 0, 0 ], // V7 (45x45)
	[ 242, 22, 2, 38, 2, 39 ], // V8 (49x49)
	[ 292, 22, 3, 36, 2, 37 ], // V9 (53x53)
	[ 346, 26, 4, 43, 1, 44 ], // V10 (57x57)
];

const ALIGNMENT_CENTERS: ReadonlyArray< ReadonlyArray< number > > = [
	[],
	[],
	[ 6, 18 ],
	[ 6, 22 ],
	[ 6, 26 ],
	[ 6, 30 ],
	[ 6, 34 ],
	[ 6, 22, 38 ],
	[ 6, 24, 42 ],
	[ 6, 26, 46 ],
	[ 6, 28, 50 ],
];

// GF(256) lookup tables with primitive polynomial x^8 + x^4 + x^3 + x^2 + 1 (0x11d).
const GF_EXP = new Uint8Array( 512 );
const GF_LOG = new Uint8Array( 256 );
( () => {
	let x = 1;
	for ( let i = 0; i < 255; i++ ) {
		GF_EXP[ i ] = x;
		GF_LOG[ x ] = i;
		x <<= 1;
		if ( x & 0x100 ) {
			x ^= 0x11d;
		}
	}
	for ( let i = 255; i < 512; i++ ) {
		GF_EXP[ i ] = GF_EXP[ i - 255 ] ?? 0;
	}
} )();

function gfMul( a: number, b: number ): number {
	if ( a === 0 || b === 0 ) {
		return 0;
	}
	return GF_EXP[ ( GF_LOG[ a ] ?? 0 ) + ( GF_LOG[ b ] ?? 0 ) ] ?? 0;
}

function buildGeneratorPoly( degree: number ): Uint8Array {
	let poly: Uint8Array< ArrayBufferLike > = new Uint8Array( [ 1 ] );
	for ( let i = 0; i < degree; i++ ) {
		const next = new Uint8Array( poly.length + 1 );
		const factor = GF_EXP[ i ] ?? 1;
		for ( let j = 0; j < poly.length; j++ ) {
			const c = poly[ j ] ?? 0;
			next[ j ] = ( next[ j ] ?? 0 ) ^ c;
			next[ j + 1 ] = ( next[ j + 1 ] ?? 0 ) ^ gfMul( c, factor );
		}
		poly = next;
	}
	return poly;
}

function computeReedSolomon( data: Uint8Array, ecCount: number ): Uint8Array {
	const gen = buildGeneratorPoly( ecCount );
	const res = new Uint8Array( ecCount );
	for ( let i = 0; i < data.length; i++ ) {
		const factor = ( data[ i ] ?? 0 ) ^ ( res[ 0 ] ?? 0 );
		res.copyWithin( 0, 1 );
		res[ ecCount - 1 ] = 0;
		for ( let j = 0; j < ecCount; j++ ) {
			res[ j ] = ( res[ j ] ?? 0 ) ^ gfMul( gen[ j + 1 ] ?? 0, factor );
		}
	}
	return res;
}

function encodeBytes( text: string ): Uint8Array {
	return new TextEncoder().encode( text );
}

function selectVersion( byteLen: number ): number {
	for ( let v = 1; v < VERSION_TABLE.length; v++ ) {
		const row = VERSION_TABLE[ v ];
		if ( ! row ) {
			continue;
		}
		const [ , , g1Blocks, g1Data, g2Blocks, g2Data ] = row;
		const totalDataCw = g1Blocks * g1Data + g2Blocks * g2Data;
		const countBits = v <= 9 ? 8 : 16;
		const overheadBits = 4 + countBits;
		const capacityBytes = Math.floor( ( totalDataCw * 8 - overheadBits ) / 8 );
		if ( byteLen <= capacityBytes ) {
			return v;
		}
	}
	throw new Error( 'QR payload exceeds supported version 10 capacity.' );
}

function buildCodewords( bytes: Uint8Array, version: number ): Uint8Array {
	const row = VERSION_TABLE[ version ];
	if ( ! row ) {
		throw new Error( 'Invalid QR version.' );
	}
	const [ totalCw, ecPerBlock, g1Blocks, g1Data, g2Blocks, g2Data ] = row;
	const totalDataCw = g1Blocks * g1Data + g2Blocks * g2Data;

	const bits: number[] = [];
	const pushBits = ( val: number, len: number ) => {
		for ( let i = len - 1; i >= 0; i-- ) {
			bits.push( ( val >>> i ) & 1 );
		}
	};

	// Byte mode indicator (0100) + character count.
	pushBits( 0b0100, 4 );
	pushBits( bytes.length, version <= 9 ? 8 : 16 );
	for ( let i = 0; i < bytes.length; i++ ) {
		pushBits( bytes[ i ] ?? 0, 8 );
	}

	const maxDataBits = totalDataCw * 8;
	const terminatorLen = Math.min( 4, maxDataBits - bits.length );
	pushBits( 0, terminatorLen );
	while ( bits.length % 8 !== 0 ) {
		bits.push( 0 );
	}

	const dataCw = new Uint8Array( totalDataCw );
	let byteIdx = 0;
	for ( let i = 0; i < bits.length; i += 8 ) {
		let b = 0;
		for ( let j = 0; j < 8; j++ ) {
			b = ( b << 1 ) | ( bits[ i + j ] ?? 0 );
		}
		dataCw[ byteIdx++ ] = b;
	}
	let padToggle = 0;
	while ( byteIdx < totalDataCw ) {
		dataCw[ byteIdx++ ] = padToggle === 0 ? 0xec : 0x11;
		padToggle ^= 1;
	}

	const dataBlocks: Uint8Array[] = [];
	const ecBlocks: Uint8Array[] = [];
	let offset = 0;
	for ( let b = 0; b < g1Blocks; b++ ) {
		const slice = dataCw.subarray( offset, offset + g1Data );
		dataBlocks.push( slice );
		ecBlocks.push( computeReedSolomon( slice, ecPerBlock ) );
		offset += g1Data;
	}
	for ( let b = 0; b < g2Blocks; b++ ) {
		const slice = dataCw.subarray( offset, offset + g2Data );
		dataBlocks.push( slice );
		ecBlocks.push( computeReedSolomon( slice, ecPerBlock ) );
		offset += g2Data;
	}

	const result = new Uint8Array( totalCw );
	let outIdx = 0;
	const maxDataLen = Math.max( g1Data, g2Data );
	for ( let i = 0; i < maxDataLen; i++ ) {
		for ( const blk of dataBlocks ) {
			if ( i < blk.length ) {
				result[ outIdx++ ] = blk[ i ] ?? 0;
			}
		}
	}
	for ( let i = 0; i < ecPerBlock; i++ ) {
		for ( const blk of ecBlocks ) {
			result[ outIdx++ ] = blk[ i ] ?? 0;
		}
	}

	return result;
}

function createMatrix( version: number ): {
	size: number;
	modules: Uint8Array;
	isFunc: Uint8Array;
} {
	const size = version * 4 + 17;
	const modules = new Uint8Array( size * size );
	const isFunc = new Uint8Array( size * size );

	const setFunc = ( r: number, c: number, dark: boolean ) => {
		if ( r < 0 || c < 0 || r >= size || c >= size ) {
			return;
		}
		const idx = r * size + c;
		modules[ idx ] = dark ? 1 : 0;
		isFunc[ idx ] = 1;
	};

	const drawFinder = ( top: number, left: number ) => {
		for ( let dr = -1; dr <= 7; dr++ ) {
			for ( let dc = -1; dc <= 7; dc++ ) {
				const in7 = dr >= 0 && dr <= 6 && dc >= 0 && dc <= 6;
				const dark =
					in7 &&
					( dr === 0 ||
						dr === 6 ||
						dc === 0 ||
						dc === 6 ||
						( dr >= 2 && dr <= 4 && dc >= 2 && dc <= 4 ) );
				setFunc( top + dr, left + dc, dark );
			}
		}
	};

	drawFinder( 0, 0 );
	drawFinder( 0, size - 7 );
	drawFinder( size - 7, 0 );

	// Timing patterns.
	for ( let i = 8; i < size - 8; i++ ) {
		setFunc( 6, i, i % 2 === 0 );
		setFunc( i, 6, i % 2 === 0 );
	}

	// Alignment patterns.
	const centers = ALIGNMENT_CENTERS[ version ] ?? [];
	for ( const cr of centers ) {
		for ( const cc of centers ) {
			const overlapsFinder =
				( cr <= 8 && cc <= 8 ) ||
				( cr <= 8 && cc >= size - 9 ) ||
				( cr >= size - 9 && cc <= 8 );
			if ( overlapsFinder ) {
				continue;
			}
			for ( let dr = -2; dr <= 2; dr++ ) {
				for ( let dc = -2; dc <= 2; dc++ ) {
					const dark = Math.max( Math.abs( dr ), Math.abs( dc ) ) !== 1;
					setFunc( cr + dr, cc + dc, dark );
				}
			}
		}
	}

	// Reserve format info cells & dark module.
	for ( let i = 0; i < 9; i++ ) {
		if ( i !== 6 ) {
			setFunc( 8, i, false );
			setFunc( i, 8, false );
		}
	}
	for ( let i = 0; i < 8; i++ ) {
		setFunc( 8, size - 1 - i, false );
		if ( i < 7 ) {
			setFunc( size - 1 - i, 8, false );
		}
	}
	setFunc( size - 8, 8, true );

	// Version info for versions >= 7.
	if ( version >= 7 ) {
		let rem = version;
		for ( let i = 0; i < 12; i++ ) {
			rem = ( rem << 1 ) ^ ( ( rem >>> 11 ) * 0x1f25 );
		}
		const bits = ( version << 12 ) | rem;
		for ( let i = 0; i < 18; i++ ) {
			const dark = ( ( bits >>> i ) & 1 ) === 1;
			const r = Math.floor( i / 3 );
			const c = size - 11 + ( i % 3 );
			setFunc( r, c, dark );
			setFunc( c, r, dark );
		}
	}

	return { size, modules, isFunc };
}

function drawCodewords(
	size: number,
	modules: Uint8Array,
	isFunc: Uint8Array,
	codewords: Uint8Array
): void {
	let bitIdx = 0;
	const totalBits = codewords.length * 8;
	let upward = true;

	for ( let right = size - 1; right >= 1; right -= 2 ) {
		if ( right === 6 ) {
			right = 5;
		}
		for ( let vert = 0; vert < size; vert++ ) {
			const r = upward ? size - 1 - vert : vert;
			for ( let j = 0; j < 2; j++ ) {
				const c = right - j;
				const idx = r * size + c;
				if ( isFunc[ idx ] ) {
					continue;
				}
				let dark = false;
				if ( bitIdx < totalBits ) {
					const cw = codewords[ bitIdx >>> 3 ] ?? 0;
					dark = ( ( cw >>> ( 7 - ( bitIdx & 7 ) ) ) & 1 ) === 1;
					bitIdx++;
				}
				modules[ idx ] = dark ? 1 : 0;
			}
		}
		upward = ! upward;
	}
}

function applyMaskAndFormat(
	size: number,
	modules: Uint8Array,
	isFunc: Uint8Array,
	maskPattern: number
): Uint8Array {
	const out = new Uint8Array( modules );
	for ( let r = 0; r < size; r++ ) {
		for ( let c = 0; c < size; c++ ) {
			const idx = r * size + c;
			if ( isFunc[ idx ] ) {
				continue;
			}
			let invert = false;
			switch ( maskPattern ) {
				case 0:
					invert = ( r + c ) % 2 === 0;
					break;
				case 1:
					invert = r % 2 === 0;
					break;
				case 2:
					invert = c % 3 === 0;
					break;
				case 3:
					invert = ( r + c ) % 3 === 0;
					break;
				case 4:
					invert = ( Math.floor( r / 2 ) + Math.floor( c / 3 ) ) % 2 === 0;
					break;
				case 5:
					invert = ( ( r * c ) % 2 ) + ( ( r * c ) % 3 ) === 0;
					break;
				case 6:
					invert = ( ( ( r * c ) % 2 ) + ( ( r * c ) % 3 ) ) % 2 === 0;
					break;
				case 7:
					invert = ( ( ( r + c ) % 2 ) + ( ( r * c ) % 3 ) ) % 2 === 0;
					break;
			}
			if ( invert ) {
				out[ idx ] = ( out[ idx ] ?? 0 ) ^ 1;
			}
		}
	}

	// Format info: ECC Level M (00) + 3-bit mask.
	const data = ( 0b00 << 3 ) | maskPattern;
	let rem = data;
	for ( let i = 0; i < 10; i++ ) {
		rem = ( rem << 1 ) ^ ( ( rem >>> 9 ) * 0x537 );
	}
	const bits = ( ( data << 10 ) | rem ) ^ 0x5412;

	for ( let i = 0; i <= 5; i++ ) {
		const bit = ( bits >>> i ) & 1;
		out[ 8 * size + i ] = bit;
	}
	out[ 8 * size + 7 ] = ( bits >>> 6 ) & 1;
	out[ 8 * size + 8 ] = ( bits >>> 7 ) & 1;
	out[ 7 * size + 8 ] = ( bits >>> 8 ) & 1;
	for ( let i = 9; i < 15; i++ ) {
		out[ ( 14 - i ) * size + 8 ] = ( bits >>> i ) & 1;
	}
	for ( let i = 0; i < 8; i++ ) {
		out[ 8 * size + ( size - 1 - i ) ] = ( bits >>> ( 14 - i ) ) & 1;
	}
	for ( let i = 0; i < 7; i++ ) {
		out[ ( size - 1 - i ) * size + 8 ] = ( bits >>> i ) & 1;
	}

	return out;
}

function penaltyScore( size: number, mat: Uint8Array ): number {
	let score = 0;
	// N1: horizontal & vertical runs >= 5.
	for ( let r = 0; r < size; r++ ) {
		let runColor = mat[ r * size ] ?? 0;
		let runLen = 1;
		for ( let c = 1; c < size; c++ ) {
			const val = mat[ r * size + c ] ?? 0;
			if ( val === runColor ) {
				runLen++;
			} else {
				if ( runLen >= 5 ) {
					score += 3 + ( runLen - 5 );
				}
				runColor = val;
				runLen = 1;
			}
		}
		if ( runLen >= 5 ) {
			score += 3 + ( runLen - 5 );
		}
	}
	for ( let c = 0; c < size; c++ ) {
		let runColor = mat[ c ] ?? 0;
		let runLen = 1;
		for ( let r = 1; r < size; r++ ) {
			const val = mat[ r * size + c ] ?? 0;
			if ( val === runColor ) {
				runLen++;
			} else {
				if ( runLen >= 5 ) {
					score += 3 + ( runLen - 5 );
				}
				runColor = val;
				runLen = 1;
			}
		}
		if ( runLen >= 5 ) {
			score += 3 + ( runLen - 5 );
		}
	}
	// N2: 2x2 blocks.
	for ( let r = 0; r < size - 1; r++ ) {
		for ( let c = 0; c < size - 1; c++ ) {
			const v = mat[ r * size + c ] ?? 0;
			if (
				v === ( mat[ r * size + c + 1 ] ?? 0 ) &&
				v === ( mat[ ( r + 1 ) * size + c ] ?? 0 ) &&
				v === ( mat[ ( r + 1 ) * size + c + 1 ] ?? 0 )
			) {
				score += 3;
			}
		}
	}
	return score;
}

function escapeXmlAttr( value: string ): string {
	return value
		.replace( /&/g, '&amp;' )
		.replace( /"/g, '&quot;' )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' );
}

/**
 * Renders a crisp, deterministic QR Code SVG string for the provided URL/text.
 * Zero inline style attributes and zero external network dependencies.
 *
 * @param text  URL or text payload to encode.
 * @param label Accessible aria-label for the SVG.
 */
export function renderQrSvg( text: string, label = 'QR Code' ): string {
	const bytes = encodeBytes( text );
	const version = selectVersion( bytes.length );
	const codewords = buildCodewords( bytes, version );
	const { size, modules, isFunc } = createMatrix( version );
	drawCodewords( size, modules, isFunc, codewords );

	let bestMask = 0;
	let bestScore = Number.MAX_SAFE_INTEGER;
	let bestMat = modules;

	for ( let mask = 0; mask < 8; mask++ ) {
		const candidate = applyMaskAndFormat( size, modules, isFunc, mask );
		const score = penaltyScore( size, candidate );
		if ( score < bestScore ) {
			bestScore = score;
			bestMask = mask;
			bestMat = candidate;
		}
	}

	void bestMask;

	const quiet = 4;
	const viewSize = size + quiet * 2;
	const pathParts: string[] = [];

	for ( let r = 0; r < size; r++ ) {
		for ( let c = 0; c < size; c++ ) {
			if ( bestMat[ r * size + c ] === 1 ) {
				pathParts.push( `M${ c + quiet },${ r + quiet }h1v1h-1z` );
			}
		}
	}

	return (
		`<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${ viewSize } ${ viewSize }" ` +
		`class="roi-offline-qr__svg" role="img" aria-label="${ escapeXmlAttr( label ) }" shape-rendering="crispEdges">` +
		`<rect width="${ viewSize }" height="${ viewSize }" fill="#ffffff"/>` +
		`<path d="${ pathParts.join( '' ) }" fill="#000000"/>` +
		`</svg>`
	);
}
