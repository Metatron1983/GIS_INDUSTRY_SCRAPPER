<?php

namespace GispScraper\helpers;

use GispScraper\helpers\interfaces\DocumentValidatorInterface;

/**
 * @file
 * Определение типа файла: Content-Type, затем magic bytes.
 *
 * MIME-соответствия вынесены в config/content_types.php, сигнатуры —
 * в FileTypeDetector. Класс только применяет их в нужном порядке.
 */
class DocumentValidator implements DocumentValidatorInterface
{
    /**
     * Карта Content-Type → расширение.
     * @var array<string, string>
     */
    private array $contentTypes;

    /**
     * Определитель по сигнатуре.
     * @var FileTypeDetector
     */
    private FileTypeDetector $fileTypeDetector;

    /**
     * Конструктор.
     *
     * @param array<string, string>  $contentTypes     Карта MIME → расширение.
     * @param FileTypeDetector|null  $fileTypeDetector Определитель по сигнатуре.
     */
    public function __construct(array $contentTypes = [], ?FileTypeDetector $fileTypeDetector = null)
    {
        $this->contentTypes = $contentTypes !== []
            ? $contentTypes
            : require __DIR__ . '/../../config/content_types.php';
        $this->fileTypeDetector = $fileTypeDetector ?? new FileTypeDetector();
    }

    /**
     * Определяет расширение файла.
     *
     * @param string $filePath    Путь к скачанному файлу.
     * @param string $contentType Content-Type из ответа.
     * @return string Расширение или 'unknown'.
     */
    public function detectExtension(string $filePath, string $contentType): string
    {
        $fromContentType = $this->getExtensionFromContentType($contentType);
        if ($fromContentType !== 'unknown') {
            return $fromContentType;
        }

        return $this->detectExtensionByMagicBytes($filePath);
    }

    /**
     * Определяет расширение по Content-Type.
     *
     * @param string $contentType Content-Type.
     * @return string Расширение или 'unknown'.
     */
    public function getExtensionFromContentType(string $contentType): string
    {
        foreach ($this->contentTypes as $needle => $extension) {
            if (strpos($contentType, $needle) !== false) {
                return $extension;
            }
        }

        return 'unknown';
    }

    /**
     * Определяет расширение по сигнатуре файла.
     *
     * @param string $filePath Путь к файлу.
     * @return string Расширение или 'unknown'.
     */
    public function detectExtensionByMagicBytes(string $filePath): string
    {
        return $this->fileTypeDetector->detectByMagicBytes($filePath);
    }
}
