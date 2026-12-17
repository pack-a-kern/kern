"""Statement PDFs built in the test, word by word where it sits on the page.

Never a real statement: a bank's PDF is somebody's account history. These are drawn with the
standard Helvetica font, whose widths every PDF reader knows, so a word's position on the page is
exactly the one written here.
"""

import io

from pypdf import PdfWriter
from pypdf.generic import DecodedStreamObject, DictionaryObject, NameObject

PAGE_WIDTH = 595.0
PAGE_HEIGHT = 842.0
FONT_SIZE = 9.0

# A piece of text and where its left edge and top sit, in points from the page's top-left corner.
Placed = tuple[float, float, str]


def positioned_pdf(pages: list[list[Placed]]) -> bytes:
    """A PDF of these pages, each piece of text drawn where it is placed."""
    writer = PdfWriter()

    for placed in pages:
        page = writer.add_blank_page(width=PAGE_WIDTH, height=PAGE_HEIGHT)
        font = DictionaryObject()
        font[NameObject("/Type")] = NameObject("/Font")
        font[NameObject("/Subtype")] = NameObject("/Type1")
        font[NameObject("/BaseFont")] = NameObject("/Helvetica")
        fonts = DictionaryObject()
        fonts[NameObject("/F1")] = font
        resources = DictionaryObject()
        resources[NameObject("/Font")] = fonts
        page[NameObject("/Resources")] = resources

        # Each piece placed by its text matrix; a PDF's y runs up from the bottom of the page.
        operators = [
            f"BT /F1 {FONT_SIZE} Tf 1 0 0 1 {x} {PAGE_HEIGHT - top - FONT_SIZE} Tm "
            f"({_escaped(text)}) Tj ET"
            for x, top, text in placed
        ]
        stream = DecodedStreamObject()
        stream.set_data(("\n".join(operators) + "\n").encode("latin-1"))
        page.replace_contents(stream.flate_encode())

    buffer = io.BytesIO()
    writer.write(buffer)

    return buffer.getvalue()


def _escaped(text: str) -> str:
    return text.replace("\\", "\\\\").replace("(", "\\(").replace(")", "\\)")
