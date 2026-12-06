"""Extract OCR text and create searchable PDFs for scanned manuscripts."""

from __future__ import annotations

import csv
import io
import json
import os
import re
import subprocess
import sys
import tempfile
from pathlib import Path

import pymupdf as fitz


MAX_PDF_PAGES = int(os.environ.get("SRAMS_OCR_MAX_PAGES", "200"))
MAX_TEXT_CHARS = int(os.environ.get("SRAMS_OCR_MAX_CHARS", "2000000"))
OCR_DPI = int(os.environ.get("SRAMS_OCR_DPI", "300"))
OCR_LANGUAGE = os.environ.get("SRAMS_OCR_LANGUAGE", "eng+fil")
TESSERACT = os.environ.get("SRAMS_TESSERACT_PATH", "tesseract")


def has_enough_native_text(text: str) -> bool:
    return len(re.findall(r"[\w]", text, flags=re.UNICODE)) >= 35


def recognize_image(image_path: Path) -> tuple[str, list[dict[str, str]]]:
    result = subprocess.run(
        [TESSERACT, str(image_path), "stdout", "-l", OCR_LANGUAGE, "--psm", "3", "tsv"],
        check=False,
        capture_output=True,
        text=True,
        encoding="utf-8",
        errors="replace",
        timeout=120,
    )
    if result.returncode != 0:
        detail = result.stderr.strip() or f"Tesseract exited with code {result.returncode}"
        raise RuntimeError(detail)

    words: list[dict[str, str]] = []
    lines: dict[tuple[str, str, str, str], list[str]] = {}
    for row in csv.DictReader(io.StringIO(result.stdout), delimiter="\t"):
        text = (row.get("text") or "").strip()
        if row.get("level") != "5" or not text:
            continue
        words.append(row)
        key = (row.get("page_num", "1"), row.get("block_num", "0"),
               row.get("par_num", "0"), row.get("line_num", "0"))
        lines.setdefault(key, []).append(text)

    return "\n".join(" ".join(parts) for parts in lines.values()), words


def insert_searchable_words(page: fitz.Page, words: list[dict[str, str]], scale_x: float, scale_y: float) -> None:
    for word in words:
        try:
            left = float(word["left"]) * scale_x
            top = float(word["top"]) * scale_y
            height = float(word["height"]) * scale_y
            text = word["text"].strip()
            if text and height > 0:
                page.insert_text(
                    (left, top + height), text,
                    fontname="helv", fontsize=max(4, min(36, height * 0.8)),
                    render_mode=3, overlay=True,
                )
        except (KeyError, ValueError, RuntimeError):
            continue


def process_pdf(path: Path, output_pdf: Path) -> tuple[int, bool, str, bool]:
    with fitz.open(path) as document:
        if document.needs_pass:
            raise RuntimeError("Password-protected PDFs cannot be OCR processed.")
        page_count = len(document)
        if page_count < 1:
            raise RuntimeError("The PDF has no pages.")
        if page_count > MAX_PDF_PAGES:
            raise RuntimeError(f"The PDF exceeds the OCR limit of {MAX_PDF_PAGES} pages.")

        page_texts: list[str] = []
        scanned = False
        with tempfile.TemporaryDirectory(prefix="srams-ocr-") as temp_dir:
            temp_path = Path(temp_dir)
            scale = OCR_DPI / 72
            for page_number, page in enumerate(document, start=1):
                native_text = page.get_text("text").strip()
                if has_enough_native_text(native_text):
                    page_texts.append(native_text)
                    continue

                scanned = True
                image_path = temp_path / f"page-{page_number:04d}.png"
                pixmap = page.get_pixmap(matrix=fitz.Matrix(scale, scale), alpha=False)
                pixmap.save(image_path)
                recognized, words = recognize_image(image_path)
                insert_searchable_words(page, words, page.rect.width / pixmap.width,
                                        page.rect.height / pixmap.height)
                page_texts.append("\n".join(part for part in (native_text, recognized) if part))

        if scanned:
            document.save(output_pdf, garbage=4, deflate=True)

    return page_count, scanned, "\n\n".join(page_texts), scanned


def process_image(path: Path, output_pdf: Path) -> tuple[int, bool, str, bool]:
    pixmap = fitz.Pixmap(path)
    page_width = pixmap.width * 72 / OCR_DPI
    page_height = pixmap.height * 72 / OCR_DPI
    text, words = recognize_image(path)

    document = fitz.open()
    page = document.new_page(width=page_width, height=page_height)
    page.insert_image(page.rect, filename=str(path))
    insert_searchable_words(page, words, 72 / OCR_DPI, 72 / OCR_DPI)
    document.save(output_pdf, garbage=4, deflate=True)
    document.close()
    return 1, True, text, True


def main() -> int:
    if len(sys.argv) != 3:
        print("Usage: ocr_document.py <pdf-or-image> <searchable-output.pdf>", file=sys.stderr)
        return 2

    path = Path(sys.argv[1]).resolve(strict=True)
    output_pdf = Path(sys.argv[2]).resolve()
    extension = path.suffix.lower()
    if extension == ".pdf":
        pages, scanned, text, searchable_pdf = process_pdf(path, output_pdf)
    elif extension in {".jpg", ".jpeg", ".png"}:
        pages, scanned, text, searchable_pdf = process_image(path, output_pdf)
    else:
        raise RuntimeError("Only PDF, JPG, JPEG, and PNG files can be OCR processed.")

    text = text[:MAX_TEXT_CHARS]
    json.dump(
        {"page_count": pages, "is_scanned": scanned, "text": text,
         "searchable_pdf": searchable_pdf},
        sys.stdout,
        ensure_ascii=False,
    )
    sys.stdout.write("\n")
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except Exception as error:
        print(f"OCR error: {error}", file=sys.stderr)
        raise SystemExit(1)
