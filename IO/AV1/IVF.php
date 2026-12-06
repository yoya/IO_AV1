<?php

/*
  IO_IVF class
  (c) 2019/06/16 yoya@awm.jp
  https://wiki.multimedia.cx/index.php/IVF
 */

if (is_readable('vendor/autoload.php')) {
    require 'vendor/autoload.php';
} else {
    require_once 'IO/Bit.php';
    require_once 'IO/AV1/OBU.php';
}

class IO_AV1_IVF {
    static function isIVF($data) {
        if (strlen($data) < 32) {
            return false;
        }
        if (substr($data, 0, 4) !== "DKIF") {
            return false;
        }
        $version = ord($data[4]) + 0x100*ord($data[5]);
        if ($version !== 0) {
            fprintf(STDERR, "DKIF version:$version should be 0\n");
            return false;
        }
        return true;
    }
    function parse($data, $opts = array()) {
        $bit = new IO_Bit();
        $this->_ivfData = $data;
        $bit->input($data);
        $this->signature = $bit->getData(4);
        $this->version = $bit->getUI16LE();
        $this->headerLength = $bit->getUI16LE();
        $this->codec = $bit->getData(4);
        $this->width = $bit->getUI16LE();
        $this->height = $bit->getUI16LE();
        $this->fpsNum = $bit->getUI32LE();
        $this->fpsDenom = $bit->getUI32LE();
        $this->fps = $this->fpsNum / $this->fpsDenom;
        // frame count in the header (may be 0 or 0xFFFFFFFF when the writer could not seek back)
        $this->frameNum = $bit->getUI32LE();
        $bit->incrementOffset(4, 0);
        $this->frames = [];
        // read frames until the data ends, regardless of the header count
        while ($bit->hasNextData(1)) {
            $frame = [];
            list($frameOffset, $dummy) = $bit->getOffset();
            $frame["frameSize"] = $bit->getUI32LE();
            $frame["timestamp"] = $bit->getUI64LE();
            $payload = $bit->getData($frame["frameSize"]);
            $frame["payload"] = $payload;
            $frame["_offset"] = $frameOffset;  // offset of the frame header
            try {
                $obu = new IO_AV1_OBU();
                $obu->parse($payload);
                $frame["obu"] = $obu;
            } catch (Exception $e) {
                throw $e;
            }
            $this->frames []= $frame;
        }
    }
    function getFrameNum() {
        return count($this->frames);
    }
    function getPayload($i) {
        return $this->frames[$i]["payload"];
    }
    /*
     * IVF header from the fields (the 4 bytes after frameNum from the input),
     * frameSize from the built OBUs, timestamps as parsed.
     */
    function build($opts = array()) {
        $bit = new IO_Bit();
        foreach (array("signature" => $this->signature, "codec" => $this->codec) as $name => $value) {
            if ((! is_string($value)) || (strlen($value) !== 4)) {
                throw new Exception("build: $name:".var_export($value, true)." is not 4 bytes");
            }
        }
        $bit->putData($this->signature);
        $bit->putUI16LE($this->checkUInt("version", $this->version, 0xffff));
        $bit->putUI16LE($this->checkUInt("headerLength", $this->headerLength, 0xffff));
        $bit->putData($this->codec);
        $bit->putUI16LE($this->checkUInt("width", $this->width, 0xffff));
        $bit->putUI16LE($this->checkUInt("height", $this->height, 0xffff));
        $bit->putUI32LE($this->checkUInt("fpsNum", $this->fpsNum, 0xffffffff));
        $bit->putUI32LE($this->checkUInt("fpsDenom", $this->fpsDenom, 0xffffffff));
        $bit->putUI32LE($this->checkUInt("frameNum", $this->frameNum, 0xffffffff));
        $bit->putData(substr($this->_ivfData, 28, 4));
        foreach ($this->frames as $i => $frame) {
            $payload = isset($frame["obu"]) ? $frame["obu"]->build($opts) : $frame["payload"];
            $bit->putUI32LE($this->checkUInt("frameSize", strlen($payload), 0xffffffff));
            $timestamp = $frame["timestamp"];
            if (is_int($timestamp)) {
                $bit->putUI32LE($timestamp & 0xffffffff);
                $bit->putUI32LE(($timestamp >> 32) & 0xffffffff);
            } else {
                // getUI64LE() returns a float from 2^63; copy the bytes if unchanged
                $orig = isset($frame["_offset"]) ? substr($this->_ivfData, $frame["_offset"] + 4, 8) : '';
                $b = new IO_Bit();
                $b->input($orig);
                if ((strlen($orig) !== 8) || ($b->getUI64LE() !== $timestamp)) {
                    throw new Exception("build: frames[$i] timestamp:".var_export($timestamp, true)." is not an int");
                }
                $bit->putData($orig);
            }
            $bit->putData($payload);
        }
        return $bit->output();
    }
    function checkUInt($name, $value, $max) {
        if ((! is_int($value)) || ($value < 0) || ($max < $value)) {
            throw new Exception("build: $name:".var_export($value, true)." out of range");
        }
        return $value;
    }
    function dump($opts = array()) {
        echo "signature:{$this->signature} version:{$this->version} headerLength:{$this->headerLength}\n";
        echo "codec:{$this->codec} width:{$this->width} height:{$this->height} ";
        echo "frameRate:{$this->fps}={$this->fpsNum}/{$this->fpsDenom} frameNum:{$this->frameNum}\n";
        $bitio = null;
        if (! empty($opts["hexdump"])) {
            $bitio = new IO_Bit();
            $bitio->input($this->_ivfData);
            $bitio->hexdump(0, 32);
        }
        $count_frames = count($this->frames);
        if ($this->frameNum != $count_frames) {
            fprintf(STDERR, "Warning: frameNum:{$this->frameNum} (header) != count(frames):$count_frames\n");
        }
        foreach ($this->frames as $i => $frame) {
            $frameSize = $frame["frameSize"];
            $timestamp = $frame["timestamp"];
            echo "[$i]frameSize:$frameSize time:$timestamp payload:";
            for ($j = 0 ; $j < min($frameSize, 8) ; $j++) {
                printf("%02x ", ord($frame["payload"][$j]));
            }
            echo "...\n";
            if (! is_null($bitio)) {
                $bitio->hexdump($frame["_offset"], 12);
            }
            if (isset($frame["obu"])) {
                $frame["obu"]->dump($opts);
            }
        }
    }
}
