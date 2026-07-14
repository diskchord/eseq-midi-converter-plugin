<?php
/**
 * Conversion exception for the E-SEQ/MIDI conversion engine.
 *
 * Derived from APS MIDI Prep Tool.
 * Copyright 2026 Alex's Piano Service LLC.
 * Ported and modified for WordPress/PHP.
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *     http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 *
 * @package APS_ESEQ_MIDI_Converter
 */

if ( ! class_exists( 'APS_EMC_Conversion_Exception', false ) ) {
	class APS_EMC_Conversion_Exception extends RuntimeException {
	}
}
