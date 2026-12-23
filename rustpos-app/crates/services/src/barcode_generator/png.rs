//! A PNG of black bars on a transparent background, one bit per pixel.

use super::symbols::Bar;
use super::width_of;

const SIGNATURE: [u8; 8] = [0x89, b'P', b'N', b'G', b'\r', b'\n', 0x1a, b'\n'];
/// The most that one block of a zlib stream holds without compression.
const BLOCK: usize = 65_535;

pub fn draw(bars: &[Bar], width_factor: i64, height: i64) -> Vec<u8> {
    let width = usize::try_from(width_of(bars) * width_factor).unwrap_or_default();
    let height = usize::try_from(height).unwrap_or_default();

    // Colour 0 is transparent white, and colour 1 is black.
    let mut row = vec![0_u8; 1 + width.div_ceil(8)];
    let mut x = 0;
    for bar in bars {
        let end = x + usize::try_from(bar.width * width_factor).unwrap_or_default();
        if bar.is_black {
            for pixel in x..end {
                row[1 + pixel / 8] |= 0x80 >> (pixel % 8);
            }
        }
        x = end;
    }

    let mut header = Vec::with_capacity(13);
    header.extend((width as u32).to_be_bytes());
    header.extend((height as u32).to_be_bytes());
    // One bit per pixel, a palette, and the only compression, filter and no interlace.
    header.extend([1, 3, 0, 0, 0]);

    let mut png = SIGNATURE.to_vec();
    chunk(&mut png, *b"IHDR", &header);
    chunk(&mut png, *b"PLTE", &[255, 255, 255, 0, 0, 0]);
    chunk(&mut png, *b"tRNS", &[0]);
    chunk(&mut png, *b"IDAT", &zlib(&row.repeat(height)));
    chunk(&mut png, *b"IEND", &[]);

    png
}

fn chunk(png: &mut Vec<u8>, name: [u8; 4], data: &[u8]) {
    png.extend((data.len() as u32).to_be_bytes());
    let start = png.len();
    png.extend(name);
    png.extend(data);
    let checksum = crc32(&png[start..]);
    png.extend(checksum.to_be_bytes());
}

/// A zlib stream that stores its data as it is.
fn zlib(data: &[u8]) -> Vec<u8> {
    let mut stream = vec![0x78, 0x01];
    let last = data.chunks(BLOCK).count().max(1) - 1;
    let blocks = data.chunks(BLOCK).chain(data.is_empty().then_some(data));
    for (index, block) in blocks.enumerate() {
        let length = block.len() as u16;
        stream.push(u8::from(index == last));
        stream.extend(length.to_le_bytes());
        stream.extend((!length).to_le_bytes());
        stream.extend(block);
    }
    stream.extend(adler32(data).to_be_bytes());

    stream
}

fn adler32(data: &[u8]) -> u32 {
    let (a, b) = data.iter().fold((1_u32, 0_u32), |(a, b), byte| {
        let a = (a + u32::from(*byte)) % 65_521;

        (a, (b + a) % 65_521)
    });

    b << 16 | a
}

fn crc32(data: &[u8]) -> u32 {
    !data.iter().fold(u32::MAX, |crc, byte| {
        (0..8).fold(crc ^ u32::from(*byte), |crc, _| {
            if crc & 1 == 1 { crc >> 1 ^ 0xedb8_8320 } else { crc >> 1 }
        })
    })
}
