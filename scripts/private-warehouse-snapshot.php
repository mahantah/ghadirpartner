<?php
declare(strict_types=1);

// Called only by the authenticated, temporary production diagnostic.
function privateSnapshot(PDO $db, int $revision): array {
    $root=dirname(__DIR__).'/gp-private-'.bin2hex(random_bytes(10));
    umask(0077);
    if (!mkdir($root,0700)) throw new RuntimeException();
    $tables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $counts=[];
    foreach ($tables as $t) {
        if (!preg_match('/^[a-zA-Z0-9_]+$/D',$t)) throw new RuntimeException();
        $path=$root.'/'.$t.'.sql.gz';
        $fp=gzopen($path,'wb2');
        $hash=hash_init('sha256');
        $write=static function($line) use($fp,$hash) {
            if(gzwrite($fp,$line)!==strlen($line)) throw new RuntimeException();
            hash_update($hash,$line);
        };
        $write($db->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1].";\n");
        $counts[$t]=0;
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
        $stmt=$db->query("SELECT * FROM `$t`");
        while ($row=$stmt->fetch(PDO::FETCH_NUM)) {
            $values=array_map(static fn($v)=>$v===null?'NULL':"X'".bin2hex((string)$v)."'", $row);
            $write("INSERT INTO `$t` VALUES (".implode(',',$values).");\n");
            $counts[$t]++;
        }
        $stmt->closeCursor();
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true);
        gzclose($fp);
        if(hash_file('sha256','compress.zlib://'.$path)!==hash_final($hash) ||
           (int)$db->query("SELECT COUNT(*) FROM `$t`")->fetchColumn()!==$counts[$t]) throw new RuntimeException();
    }
    $files=[];
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__,FilesystemIterator::SKIP_DOTS));
    foreach($it as $file){
        $src=$file->getPathname();
        if($src===__FILE__ || $file->isLink() || !$file->isFile()) continue;
        $rel=substr($src,strlen(__DIR__)+1);
        if(!preg_match('/\.(php|html?|js|css|json|ya?ml|htaccess|ini|sql|svg|woff2?|png|jpg|webp|ico)$/i',$rel)) continue;
        $dst=$root.'/files/'.$rel;
        if(!is_dir(dirname($dst)) && !mkdir(dirname($dst),0700,true)) throw new RuntimeException();
        if(!copy($src,$dst) || !($files[$rel]=hash_file('sha256',$src)) || hash_file('sha256',$dst)!==$files[$rel]) throw new RuntimeException();
    }
    if(!isset($files['app.html'],$files['index.php'],$files['assets/warehouse-ledger-eod-freeze-v1.js'])) throw new RuntimeException();
    $manifest=json_encode(compact('revision','counts','files'),JSON_THROW_ON_ERROR);
    if(file_put_contents($root.'/verified.json',$manifest)!==strlen($manifest)) throw new RuntimeException();
    return ['files'=>count($files),'tables'=>count($tables),'revision'=>$revision];
}
