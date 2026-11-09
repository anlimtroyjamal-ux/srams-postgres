import json
import os
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer


MODEL_NAME = os.environ.get(
    "SRAMS_SEMANTIC_MODEL", "sentence-transformers/all-MiniLM-L6-v2"
)
HOST = os.environ.get("SRAMS_SEMANTIC_HOST", "127.0.0.1")
PORT = int(os.environ.get("SRAMS_SEMANTIC_PORT", "8000"))
MAX_REQUEST_BYTES = 8 * 1024 * 1024
MAX_TEXTS = 8
MAX_TEXT_CHARS = 100_000
DIMENSIONS = 384
model = None
model_lock = threading.Lock()


def load_model():
    global model
    with model_lock:
        if model is None:
            from sentence_transformers import SentenceTransformer

            model = SentenceTransformer(MODEL_NAME)
    return model


def embed(texts):
    vectors = load_model().encode(
        texts,
        normalize_embeddings=True,
        convert_to_numpy=True,
        show_progress_bar=False,
    )
    if vectors.shape != (len(texts), DIMENSIONS):
        raise RuntimeError(f"Expected {DIMENSIONS}-dimension embeddings.")
    return [[float(value) for value in vector] for vector in vectors]


class Handler(BaseHTTPRequestHandler):
    def send_json(self, status, payload):
        body = json.dumps(payload).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        if self.path != "/health":
            self.send_json(404, {"ok": False, "error": "Not found"})
            return
        self.send_json(200, {
            "ok": True,
            "model": MODEL_NAME,
            "loaded": model is not None,
        })

    def do_POST(self):
        if self.path != "/embed":
            self.send_json(404, {"ok": False, "error": "Not found"})
            return
        try:
            length = int(self.headers.get("Content-Length", "0"))
        except ValueError:
            self.send_json(400, {"ok": False, "error": "Invalid content length"})
            return
        if length <= 0 or length > MAX_REQUEST_BYTES:
            self.send_json(413, {"ok": False, "error": "Request body is empty or too large"})
            return
        try:
            payload = json.loads(self.rfile.read(length))
        except (json.JSONDecodeError, UnicodeDecodeError):
            self.send_json(400, {"ok": False, "error": "Invalid JSON"})
            return
        texts = payload.get("texts") if isinstance(payload, dict) else None
        if (
            not isinstance(texts, list)
            or not 1 <= len(texts) <= MAX_TEXTS
            or any(
                not isinstance(text, str)
                or not text.strip()
                or len(text) > MAX_TEXT_CHARS
                for text in texts
            )
        ):
            self.send_json(422, {
                "ok": False,
                "error": f"Provide 1 to {MAX_TEXTS} non-empty texts, each at most {MAX_TEXT_CHARS} characters",
            })
            return
        try:
            self.send_json(200, {
                "ok": True,
                "model": MODEL_NAME,
                "embeddings": embed(texts),
            })
        except Exception as error:
            self.send_json(503, {
                "ok": False,
                "error": f"Embedding model unavailable: {error}",
            })

    def log_message(self, format, *args):
        print("%s - %s" % (self.address_string(), format % args))


if __name__ == "__main__":
    print(f"SRAMS embedding service ({MODEL_NAME}) listening on http://{HOST}:{PORT}")
    ThreadingHTTPServer((HOST, PORT), Handler).serve_forever()
