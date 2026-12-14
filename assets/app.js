import './stimulus_bootstrap.js';
import { session } from '@hotwired/turbo';
// Full-page navigation keeps per-response CSP nonces aligned; progress uses Turbo Frames.
session.drive = false;
