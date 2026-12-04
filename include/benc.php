<?php

/*
// +--------------------------------------------------------------------------+
// | Project:    TBDevYSE - TBDev Yuna Scatari Edition                        |
// +--------------------------------------------------------------------------+
// | This file is part of TBDevYSE. TBDevYSE is based on TBDev,               |
// | originally by RedBeard of TorrentBits, extensively modified by           |
// | Gartenzwerg.                                                             |
// |                                                                          |
// | TBDevYSE is free software; you can redistribute it and/or modify         |
// | it under the terms of the GNU General Public License as published by     |
// | the Free Software Foundation; either version 2 of the License, or        |
// | (at your option) any later version.                                      |
// |                                                                          |
// | TBDevYSE is distributed in the hope that it will be useful,              |
// | but WITHOUT ANY WARRANTY; without even the implied warranty of           |
// | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the            |
// | GNU General Public License for more details.                             |
// |                                                                          |
// | You should have received a copy of the GNU General Public License        |
// | along with TBDevYSE; if not, write to the Free Software Foundation,      |
// | Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA            |
// +--------------------------------------------------------------------------+
// |                                               Do not remove above lines! |
// +--------------------------------------------------------------------------+
*/

function benc($obj) {
	if (!is_array($obj) || !isset($obj["type"]) || !isset($obj["value"]))
		return;
	$c = $obj["value"];
	switch ($obj["type"]) {
		case "string":
			return benc_str($c);
		case "integer":
			return benc_int($c);
		case "list":
			return benc_list($c);
		case "dictionary":
			return benc_dict($c);
		default:
			return;
	}
}
function benc_str($s) {
	return strlen($s) . ":$s";
}
function benc_int($i) {
	return "i" . $i . "e";
}
function benc_list($a) {
	$s = "l";
	foreach ($a as $e) {
		$s .= benc($e);
	}
	$s .= "e";
	return $s;
}
function benc_dict($d) {
	$s = "d";
	$keys = array_keys($d);
	sort($keys);
	foreach ($keys as $k) {
		$v = $d[$k];
		$s .= benc_str($k);
		$s .= benc($v);
	}
	$s .= "e";
	return $s;
}
// Return the byte after a string, and optionally the start of its contents.
function benc_string_end($data, $offset, &$start = null) {
    $digits = strspn($data, '0123456789', $offset);
    $colon = $offset + $digits;
    if (!$digits || ($data[$colon] ?? '') !== ':')
        return null;
    $start = $colon + 1;
    $length = (int) substr($data, $offset, $digits);
    if ($length > strlen($data) - $start)
        return null;
    return $start + $length;
}

// Skip a value without materializing its children. Dictionary keys must be strings.
function benc_value_end($data, $offset) {
    $tag = $data[$offset] ?? '';
    if ($tag === 'i') {
        if (!preg_match('/\Gi(?:0|-?[1-9][0-9]*)e/', $data, $match, 0, $offset))
            return null;
        return $offset + strlen($match[0]);
    }
    if ($tag !== 'd' && $tag !== 'l')
        return benc_string_end($data, $offset);

    ++$offset;
    while (isset($data[$offset]) && $data[$offset] !== 'e') {
        if ($tag === 'd') {
            $offset = benc_string_end($data, $offset);
            if ($offset === null)
                return null;
        }
        $offset = benc_value_end($data, $offset);
        if ($offset === null)
            return null;
    }
    return isset($data[$offset]) ? $offset + 1 : null;
}

function benc_torrent_announce($data, $url) {
    if (($data[0] ?? '') !== 'd')
        return null;
    $entries = array();
    $offset = 1;
    while (isset($data[$offset]) && $data[$offset] !== 'e') {
        $valueStart = benc_string_end($data, $offset, $keyStart);
        if ($valueStart === null)
            return null;
        $key = substr($data, $keyStart, $valueStart - $keyStart);
        $offset = benc_value_end($data, $valueStart);
        if ($offset === null)
            return null;
        // Keep the original bytes, including any noncanonical key order inside info.
        $entries[$key] = substr($data, $valueStart, $offset - $valueStart);
    }
    if (($data[$offset] ?? '') !== 'e' || ($entries['info'][0] ?? '') !== 'd')
        return null;

    $announce = benc_str($url);
    $tiers = $entries['announce-list'] ?? '';
    if (str_starts_with($tiers, 'l') && $tiers !== 'le')
        $entries['announce-list'] = substr($tiers, 0, -1) . 'l' . $announce . 'ee';
    else
        $entries['announce'] = $announce;

    ksort($entries, SORT_STRING);
    $result = 'd';
    foreach ($entries as $key => $value)
        $result .= benc_str((string) $key) . $value;
    return $result . 'e';
}

function bdec_file($f, $ms) {
	$fp = fopen($f, "rb");
	if (!$fp)
		return;
	$e = fread($fp, $ms);
	fclose($fp);
	return bdec($e);
}
function bdec($s) {
	if (preg_match('/^(\d+):/', $s, $m)) {
		$l = $m[1];
		$pl = strlen($l) + 1;
		$v = substr($s, $pl, $l);
		$ss = substr($s, 0, $pl + $l);
		if (strlen($v) != $l)
			return;
		return array('type' => "string", 'value' => $v, 'strlen' => strlen($ss), 'string' => $ss);
	}
	if (preg_match('/^i(-?\d+)e/', $s, $m)) {
		$v = $m[1];
		$ss = "i" . $v . "e";
		if ($v === "-0")
			return;
		if ($v[0] == "0" && strlen($v) != 1)
			return;
		return array('type' => "integer", 'value' => $v, 'strlen' => strlen($ss), 'string' => $ss);
	}
	switch ($s[0] ?? '') {
		case "l":
			return bdec_list($s);
		case "d":
			return bdec_dict($s);
		default:
			return;
	}
}
function bdec_list($s) {
	if ($s[0] != "l")
		return;
	$sl = strlen($s);
	$i = 1;
	$v = array();
	$ss = "l";
	for (;;) {
		if ($i >= $sl)
			return;
		if ($s[$i] == "e")
			break;
		$ret = bdec(substr($s, $i));
		if (!isset($ret) || !is_array($ret))
			return;
		$v[] = $ret;
		$i += $ret["strlen"];
		$ss .= $ret["string"];
	}
	$ss .= "e";
	return array('type' => "list", 'value' => $v, 'strlen' => strlen($ss), 'string' => $ss);
}
function bdec_dict($s) {
	if ($s[0] != "d")
		return;
	$sl = strlen($s);
	$i = 1;
	$v = array();
	$ss = "d";
	for (;;) {
		if ($i >= $sl)
			return;
		if ($s[$i] == "e")
			break;
		$ret = bdec(substr($s, $i));
		if (!isset($ret) || !is_array($ret) || $ret["type"] != "string")
			return;
		$k = $ret["value"];
		$i += $ret["strlen"];
		$ss .= $ret["string"];
		if ($i >= $sl)
			return;
		$ret = bdec(substr($s, $i));
		if (!isset($ret) || !is_array($ret))
			return;
		$v[$k] = $ret;
		$i += $ret["strlen"];
		$ss .= $ret["string"];
	}
	$ss .= "e";
	return array('type' => "dictionary", 'value' => $v, 'strlen' => strlen($ss), 'string' => $ss);
}
?>