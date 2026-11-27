"""Extract searchable text from PDF and image manuscripts using Tesseract."""

from __future__ import annotations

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


def recognize_image(image_path: Path) -> str:
    result = subprocess.run(
        [TESSERACT, str(image_path), "stdout", "-l", OCR_LANGUAGE, "--psm", "3"],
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
    return result.stdout.strip()


def process_pdf(path: Path) -> tuple[int, bool, str]:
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
                page.get_pixmap(matrix=fitz.Matrix(scale, scale), alpha=False).save(image_path)
                recognized = recognize_image(image_path)
                page_texts.append("\n".join(part for part in (native_text, recognized) if part))

    return page_count, scanned, "\n\n".join(page_texts)


def process_image(path: Path) -> tuple[int, bool, str]:
    return 1, True, recognize_image(path)


def main() -> int:
    if len(sys.argv) != 2:
        print("Usage: ocr_document.py <pdf-or-image>", file=sys.stderr)
        return 2

    path = Path(sys.argv[1]).resolve(strict=True)
    extension = path.suffix.lower()
    if extension == ".pdf":
        pages, scanned, text = process_pdf(path)
    elif extension in {".jpg", ".jpeg", ".png"}:
        pages, scanned, text = process_image(path)
    else:
        raise RuntimeError("Only PDF, JPG, JPEG, and PNG files can be OCR processed.")

    text = text[:MAX_TEXT_CHARS]
    json.dump(
        {"page_count": pages, "is_scanned": scanned, "text": text},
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
