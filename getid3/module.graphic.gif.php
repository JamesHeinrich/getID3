<?php

/////////////////////////////////////////////////////////////////
/// getID3() by James Heinrich <info@getid3.org>               //
//  available at https://github.com/JamesHeinrich/getID3       //
//            or https://www.getid3.org                        //
//            or http://getid3.sourceforge.net                 //
//  see readme.txt for more details                            //
/////////////////////////////////////////////////////////////////
//                                                             //
// module.graphic.gif.php                                      //
// module for analyzing GIF Image files                        //
// dependencies: NONE                                          //
//                                                            ///
/////////////////////////////////////////////////////////////////

/**
 * @link https://www.w3.org/Graphics/GIF/spec-gif89a.txt
 * @link http://www.matthewflickinger.com/lab/whatsinagif/bits_and_bytes.asp
 * @link http://www.vurdalakov.net/misc/gif/netscape-looping-application-extension
 */

if (!defined('GETID3_INCLUDEPATH')) { // prevent path-exposing attacks that access modules directly on public webservers
	exit;
}

class getid3_gif extends getid3_handler
{
	/**
	 * @return bool
	 */
	public function Analyze() {
		$info = &$this->getid3->info;

		$info['fileformat']                  = 'gif';
		$info['video']['dataformat']         = 'gif';
		$info['video']['lossless']           = true;
		$info['video']['pixel_aspect_ratio'] = (float) 1;

		$this->fseek($info['avdataoffset']);
		$GIFheader = $this->fread(13);
		$offset = 0;

		$info['gif']['header']['raw']['identifier']            =                              substr($GIFheader, $offset, 3);
		$offset += 3;

		$magic = 'GIF';
		if ($info['gif']['header']['raw']['identifier'] != $magic) {
			$this->error('Expecting "'.getid3_lib::PrintHexBytes($magic).'" at offset '.$info['avdataoffset'].', found "'.getid3_lib::PrintHexBytes($info['gif']['header']['raw']['identifier']).'"');
			unset($info['fileformat']);
			unset($info['gif']);
			return false;
		}

		//if (!$this->getid3->option_extra_info) {
		//	$this->warning('GIF Extensions and Global Color Table not returned due to !getid3->option_extra_info');
		//}

		$info['gif']['header']['raw']['version']               =                              substr($GIFheader, $offset, 3);
		$offset += 3;
		$info['gif']['header']['raw']['width']                 = getid3_lib::LittleEndian2Int(substr($GIFheader, $offset, 2));
		$offset += 2;
		$info['gif']['header']['raw']['height']                = getid3_lib::LittleEndian2Int(substr($GIFheader, $offset, 2));
		$offset += 2;
		$info['gif']['header']['raw']['flags']                 = getid3_lib::LittleEndian2Int(substr($GIFheader, $offset, 1));
		$offset += 1;
		$info['gif']['header']['raw']['bg_color_index']        = getid3_lib::LittleEndian2Int(substr($GIFheader, $offset, 1));
		$offset += 1;
		$info['gif']['header']['raw']['aspect_ratio']          = getid3_lib::LittleEndian2Int(substr($GIFheader, $offset, 1));
		$offset += 1;

		$info['video']['resolution_x']                         = $info['gif']['header']['raw']['width'];
		$info['video']['resolution_y']                         = $info['gif']['header']['raw']['height'];
		$info['gif']['version']                                = $info['gif']['header']['raw']['version'];
		$info['gif']['header']['flags']['global_color_table']  = (bool) ($info['gif']['header']['raw']['flags'] & 0x80);
		if ($info['gif']['header']['raw']['flags'] & 0x80) {
			// Number of bits per primary color available to the original image, minus 1
			$info['gif']['header']['bits_per_pixel']  = 3 * ((($info['gif']['header']['raw']['flags'] & 0x70) >> 4) + 1);
		} else {
			$info['gif']['header']['bits_per_pixel']  = 0;
		}
		$info['gif']['header']['flags']['global_color_sorted'] = (bool) ($info['gif']['header']['raw']['flags'] & 0x40);
		if ($info['gif']['header']['flags']['global_color_table']) {
			// the number of bytes contained in the Global Color Table. To determine that
			// actual size of the color table, raise 2 to [the value of the field + 1]
			$info['gif']['header']['global_color_size'] = pow(2, ($info['gif']['header']['raw']['flags'] & 0x07) + 1);
			$info['video']['bits_per_sample']           = ($info['gif']['header']['raw']['flags'] & 0x07) + 1;
		} else {
			$info['gif']['header']['global_color_size'] = 0;
		}
		if ($info['gif']['header']['raw']['aspect_ratio'] != 0) {
			// Aspect Ratio = (Pixel Aspect Ratio + 15) / 64
			$info['gif']['header']['aspect_ratio'] = ($info['gif']['header']['raw']['aspect_ratio'] + 15) / 64;
		}

		if ($info['gif']['header']['flags']['global_color_table']) {
			$GIFcolorTable = $this->fread(3 * $info['gif']['header']['global_color_size']);
			if ($this->getid3->option_extra_info) {
				$offset = 0;
				for ($i = 0; $i < $info['gif']['header']['global_color_size']; $i++) {
					$red   = getid3_lib::LittleEndian2Int(substr($GIFcolorTable, $offset++, 1));
					$green = getid3_lib::LittleEndian2Int(substr($GIFcolorTable, $offset++, 1));
					$blue  = getid3_lib::LittleEndian2Int(substr($GIFcolorTable, $offset++, 1));
					$info['gif']['global_color_table'][$i] = (($red << 16) | ($green << 8) | ($blue));
					$info['gif']['global_color_table_rgb'][$i] = sprintf('%02X%02X%02X', $red, $green, $blue);
				}
			}
		}

		// Image Descriptor and Extension blocks
		$info['gif']['animation']['animated']   = false;
		$info['gif']['animation']['num_frames'] = 0;
		$pending_delay = 0;
		$total_delay   = 0;

		while (!$this->feof() && ($this->ftell() < $info['avdataend'])) {
			$NextBlockTest = $this->fread(1);
			if (($NextBlockTest === false) || ($NextBlockTest === '')) {
				break;
			}
			switch ($NextBlockTest) {

				case ',':
					// Image Descriptor
					$ImageDescriptor = $this->readBlockBytes(9);
					if ($ImageDescriptor === false) {
						break 2;
					}
					$flags = ord($ImageDescriptor[8]);
					if (($flags & 0x80) && ($this->readBlockBytes(3 * (1 << (($flags & 0x07) + 1))) === false)) { // Local Color Table
						break 2;
					}
					if (($this->readBlockBytes(1) === false) || !$this->skipDataSubBlocks()) { // LZW Minimum Code Size, Image Data
						break 2;
					}
					$info['gif']['animation']['num_frames']++;
					$total_delay  += $pending_delay;
					$pending_delay = 0;
					break;

				case '!':
					// GIF Extension Block
					$ExtensionHeader = $this->readBlockBytes(2);
					if ($ExtensionHeader === false) {
						break 2;
					}
					$ExtensionBlock = array();
					$ExtensionBlock['function_code'] = ord($ExtensionHeader[0]);
					$ExtensionBlock['byte_length']   = ord($ExtensionHeader[1]);
					$ExtensionBlock['data']          = null;
					$LastSubBlockLength              = $ExtensionBlock['byte_length'];
					if ($ExtensionBlock['byte_length'] > 0) {
						$ExtensionBlock['data'] = $this->readBlockBytes($ExtensionBlock['byte_length']);
						if ($ExtensionBlock['data'] === false) {
							break 2;
						}
					}

					if ($ExtensionBlock['function_code'] < 0x80) {
						// Graphic rendering extension, such as Plain Text: not an image, but it uses up the delay before it
						$pending_delay = 0;
					}

					switch ($ExtensionBlock['function_code']) {
						case 0xF9:
							// Graphic Control Extension: delay of the next image or text, in 1/100 seconds
							if ($ExtensionBlock['byte_length'] == 4) {
								$pending_delay = getid3_lib::LittleEndian2Int(substr($ExtensionBlock['data'], 1, 2));
							}
							break;

						case 0xFF:
							// Application Extension
							if ($ExtensionBlock['byte_length'] != 11) {
								$this->warning('Expected block size of the Application Extension is 11 bytes, found '.$ExtensionBlock['byte_length'].' at offset '.$this->ftell());
								break;
							}

							if (substr($ExtensionBlock['data'], 0, 11) !== 'NETSCAPE2.0'
								&& substr($ExtensionBlock['data'], 0, 11) !== 'ANIMEXTS1.0'
							) {
								$this->warning('Ignoring unsupported Application Extension '.substr($ExtensionBlock['data'], 0, 11));
								break;
							}

							// Netscape Application Block (NAB)
							$NABoffset = $this->ftell();
							$NABlength = $this->readBlockBytes(1);
							$NABdata   = (($NABlength === false) ? false : $this->readBlockBytes(ord($NABlength)));
							if ($NABdata === false) {
								break 3;
							}
							$LastSubBlockLength = ord($NABlength);
							$ExtensionBlock['data'] .= $NABlength.$NABdata;
							if (substr($ExtensionBlock['data'], 11, 2) == "\x03\x01") {
								$info['gif']['animation']['animated']   = true;
								$info['gif']['animation']['loop_count'] = getid3_lib::LittleEndian2Int(substr($ExtensionBlock['data'], 13, 2));
							} else {
								$this->warning('Expecting 03 01 at offset '.$NABoffset.', found "'.getid3_lib::PrintHexBytes(substr($ExtensionBlock['data'], 11, 2)).'"');
							}

							break;
					}

					if ($this->getid3->option_extra_info) {
						$info['gif']['extension_blocks'][] = $ExtensionBlock;
					}
					if (($LastSubBlockLength > 0) && !$this->skipDataSubBlocks()) {
						break 2;
					}
					break;

				case ';':
					$info['gif']['terminator_offset'] = $this->ftell() - 1;
					// GIF Terminator
					break 2;

				default:
					break;


			}
		}

		if ($info['gif']['animation']['num_frames'] > 1) {
			$info['gif']['animation']['animated'] = true;
			if ($total_delay > 0) {
				$info['playtime_seconds'] = (float) ($total_delay / 100);
			}
		}

		return true;
	}

	/**
	 * Read part of a GIF block, with a warning if the data ends before it.
	 *
	 * @param int $length
	 *
	 * @return string|false
	 */
	protected function readBlockBytes($length) {
		$offset = $this->ftell();
		$data   = (string) $this->fread(max(0, min($length, $this->getid3->info['avdataend'] - $offset)));
		if (strlen($data) < $length) {
			$this->warning('GIF data is truncated, expected '.$length.' bytes at offset '.$offset.', found '.strlen($data));
			return false;
		}
		return $data;
	}

	/**
	 * Skip data sub-blocks up to and including the zero-length sub-block that ends them.
	 *
	 * @return bool
	 */
	protected function skipDataSubBlocks() {
		$length = $this->readBlockBytes(1);
		while (($length !== false) && (ord($length) > 0)) {
			$data   = $this->readBlockBytes(ord($length) + 1); // includes the length of the next sub-block
			$length = (($data === false) ? false : substr($data, -1));
		}
		return ($length !== false);
	}

	/**
	 * @param int $bits
	 *
	 * @return float|int
	 */
	public function GetLSBits($bits) {
		static $bitbuffer = '';
		while (strlen($bitbuffer) < $bits) {
			$bitbuffer = str_pad(decbin(ord($this->fread(1))), 8, '0', STR_PAD_LEFT).$bitbuffer;
		}
		$value = bindec(substr($bitbuffer, 0 - $bits));
		$bitbuffer = substr($bitbuffer, 0, 0 - $bits);

		return $value;
	}

}
