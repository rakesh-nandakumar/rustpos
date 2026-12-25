//! `Barryvdh\DomPDF\Facade\Pdf`: a printable page as a PDF file.

use ironpress::{HtmlConverter, Margin, PageSize};
use laravel::task;

use crate::support::exceptions;

/// DomPDF's own font for texts beyond Latin-1.
const FONTS: [(&str, &[u8]); 2] = [
    ("DejaVu Sans", include_bytes!("../resources/fonts/DejaVuSans.ttf")),
    (
        "DejaVu Sans Bold",
        include_bytes!("../resources/fonts/DejaVuSans-Bold.ttf"),
    ),
];

/// DomPDF's margin, in points, around a page that doesn't set one.
const MARGIN: f32 = 34.0;

/// The converter calls itself for every level of the page, which takes more than a thread's usual
/// stack.
const STACK: usize = 64 << 20;

/// `Pdf::loadHTML($html)->setPaper('a4', 'landscape')`.
pub async fn landscape(html: String) -> laravel::Result<Vec<u8>> {
    convert(html, PageSize::new(841.89, 595.28), MARGIN).await
}

/// `Pdf::loadHTML($html)->setPaper('a4', 'portrait')`, for a page that sets its own margin.
pub async fn portrait(html: String) -> laravel::Result<Vec<u8>> {
    convert(html, PageSize::A4, 0.0).await
}

async fn convert(html: String, size: PageSize, margin: f32) -> laravel::Result<Vec<u8>> {
    let html = html.replace("</head>", "<style>html, body { margin: 0; padding: 0; }</style></head>");
    let work = move || {
        let mut converter = HtmlConverter::new().page_size(size).margin(Margin::uniform(margin));
        if html.contains("DejaVu") {
            for (name, font) in FONTS {
                converter = converter.add_font(name, font.to_vec());
            }
        }

        converter.convert(&html).map_err(|error| error.to_string())
    };
    let converted = task::spawn_blocking(move || {
        std::thread::Builder::new()
            .stack_size(STACK)
            .spawn(work)
            .map_err(|error| error.to_string())?
            .join()
            .unwrap_or_else(|_| Err("the converter panicked".to_owned()))
    })
    .await?;

    converted.map_err(|error| exceptions::runtime(format!("The PDF couldn't be made: {error}")))
}
