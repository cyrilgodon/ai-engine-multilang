// Témoin R7 jetable (ai-engine-tools#17 §4) : catch vide, doit sortir ROUGE.
'use strict';
try { JSON.parse('{'); } catch (e) {}
