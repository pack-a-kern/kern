"""The isolated subprocess entry point for reading a statement file.

Runs in its own process, started by `processing.statements.isolated`, never in the service — so a
workbook or PDF that unpacks to gigabytes exhausts this process and nothing else. Module-level by
necessity: the `spawn` start method imports it by path.
"""

from multiprocessing.connection import Connection

from processing.isolation import limit_memory
from processing.statements.config import StatementParseSettings
from processing.statements.errors import StatementParseError
from processing.statements.layout import StatementLayout
from processing.statements.parse import check_statement, parse_statement, read_grid

# Sent back as exactly one `(status, payload)` message:
#   ("ok", ParsedStatement | Grid | StatementCheck) - the statement, the grid, or what the file is
#   ("refused", StatementParseError) - a refusal the person can act on, as the reader raised it
#   ("too_large", str)               - the reader ran out of memory
#   ("error", str)                   - anything else; still reported, never swallowed


def read_worker(
    operation: str,
    content: bytes,
    sheet: str | None,
    layouts: tuple[StatementLayout, ...],
    settings: StatementParseSettings,
    conn: Connection,
) -> None:
    """`parse`, `grid` or `check` one file, in this process. Never raises: there is nothing else
    listening once it ends, so every outcome goes through `conn`.

    `check` looks for every one of `layouts`; `parse` reads by the one it is given, if any.
    """
    limit_memory(settings.max_worker_memory_bytes)
    try:
        result = (
            parse_statement(content, sheet, settings, layouts[0] if layouts else None)
            if operation == "parse"
            else read_grid(content, sheet, settings)
            if operation == "grid"
            else check_statement(content, settings, list(layouts))
        )
        conn.send(("ok", result))
    except StatementParseError as exc:
        conn.send(("refused", exc))
    except MemoryError:
        conn.send(("too_large", "memory limit exceeded"))
    except Exception as exc:  # deliberately broad: reported to the parent, never swallowed
        conn.send(("error", repr(exc)))
    finally:
        conn.close()
