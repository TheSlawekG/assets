<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';

final class DocumentUpload
{
    private string $name;
    private string $type;
    private string $temporaryFile;
    private int $size;
    private ?string $storedFile = null;

    public function __construct(mixed $file)
    {
        $error = is_array($file) ? ($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        if (in_array($error,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true)) {
            throw new InvalidArgumentException('The file exceeds the permitted size.');
        }
        if ($error !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
            throw new InvalidArgumentException('A valid upload is required.');
        }
        $this->temporaryFile = $file['tmp_name'];
        $this->size = (int)$file['size'];
        $limit = (int)assets_env('MAX_UPLOAD_BYTES','10485760');
        if ($this->size < 1 || $this->size > $limit) throw new InvalidArgumentException('The file is empty or exceeds the permitted size.');
        $type = (new finfo(FILEINFO_MIME_TYPE))->file($this->temporaryFile);
        if (!in_array($type,['application/pdf','image/jpeg','image/png'],true)) {
            throw new InvalidArgumentException('Only PDF, JPEG and PNG documents are permitted.');
        }
        $this->type = $type;
        $name = basename(str_replace('\\','/',(string)$file['name']));
        $this->name = assets_string(['name'=>$name],'name',255,true);
    }

    public function save(PDO $pdo, string $asset, string $actor, ?int $event = null, ?int $finding = null, bool $deduplicate = false): string
    {
        $dir = rtrim((string)assets_env('UPLOAD_DIR',dirname(__DIR__).'/storage/uploads'),'/');
        if ($deduplicate && $event !== null) {
            $existing = $pdo->prepare('SELECT BIN_TO_UUID(id) id,storage_filename FROM documents
                WHERE inspection_event_id=? AND asset_id=UUID_TO_BIN(?) AND finding_id IS NULL AND original_filename=? AND byte_size=?');
            $existing->execute([$event,$asset,$this->name,$this->size]);
            $hash = hash_file('sha256',$this->temporaryFile);
            foreach ($existing as $document) {
                $path = $dir.'/'.$document['storage_filename'];
                if ($hash !== false && is_file($path) && hash_file('sha256',$path) === $hash) return $document['id'];
            }
        }
        if (!is_dir($dir) && !@mkdir($dir,0750,true) && !is_dir($dir)) throw new RuntimeException('Document storage is unavailable.');
        $id = assets_uuid();
        $target = $dir.'/'.$id;
        if (!move_uploaded_file($this->temporaryFile,$target)) throw new RuntimeException('Document storage failed.');
        $this->storedFile = $target;
        chmod($target,0640);
        $pdo->prepare('INSERT INTO documents(id,asset_id,inspection_event_id,finding_id,original_filename,storage_filename,content_type,byte_size,uploaded_by)
            VALUES(UUID_TO_BIN(?),UUID_TO_BIN(?),?,?,?,?,?,?,?)')
            ->execute([$id,$asset,$event,$finding,$this->name,$id,$this->type,$this->size,$actor]);
        assets_audit($pdo,$actor,'upload','document',$id,[
            'asset_id'=>$asset,'inspection_event_id'=>$event,'finding_id'=>$finding,'filename'=>$this->name,
        ]);
        return $id;
    }

    public function discard(): void
    {
        if ($this->storedFile !== null) {
            unlink($this->storedFile);
            $this->storedFile = null;
        }
    }
}
