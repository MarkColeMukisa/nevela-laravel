<?php

namespace Nevela\Laravel\Assistant;

use RuntimeException;

/** Why a file's text can't be given (Assistant\FileText), in words for the person who chose it. */
final class FileTextRefused extends RuntimeException {}
