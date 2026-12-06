<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A file our own readers refuse, with a message written for the person who
 * uploaded it ("the PDF has no text in it (is it a scanned picture?) ...").
 * The import endpoints show this message; any other reader error (a library's,
 * which may hold server paths) is logged and answered with SheetReader::UNREADABLE.
 */
class UnreadableFile extends RuntimeException {}
