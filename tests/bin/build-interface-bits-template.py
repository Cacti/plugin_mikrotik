#!/usr/bin/env python3
"""Build a standalone Cacti template export that adds a
'MikroTik - Interfaces - Traffic (bits/sec)' graph template to the
'MikroTik - Interfaces' data query, cloned from the packaged
'MikroTik - Interfaces - Bytes Tx/Rx' template with the 'Turn Bytes into Bits'
CDEF applied. Every dependency is carried, because Cacti's import resolves
hashes only within the imported file. The signed device package itself is
left untouched.

Usage: python3 tests/bin/build-interface-bits-template.py \\
           templates/MikroTik_Device.xml.gz templates/MikroTik_Interfaces_Traffic_bits.xml
"""
import base64, gzip, hashlib, re, sys

src, dst = sys.argv[1], sys.argv[2]
s = gzip.open(src, 'rt', encoding='utf-8').read() if src.endswith('.gz') else open(src, encoding='utf-8').read()

# A device package embeds the template export as a base64 <file>.
if '<files>' in s:
	for data in re.findall(r'<data>(.*?)</data>', s, re.S):
		inner = base64.b64decode(data).decode('utf-8', 'replace')
		if inner.lstrip().startswith('<cacti>'):
			s = inner
			break

BYTES_GT = 'hash_00010369ccb07edd51939407892ac334812c9a'
IFACE_DQ = 'hash_04010325e2a46f8b3e160aed7e1d4ef3504cc3'
BITS_CDEF = 'hash_05010373f95f8b77b5508157d64047342c421e'

top = {}
order = []
for m in re.finditer(r'^\t<(hash_[0-9a-f]{38})>\n.*?^\t</\1>\n', s, re.S | re.M):
	top[m.group(1)] = m.group(0)
	order.append(m.group(1))

owner = {}
for h, block in top.items():
	for d in re.findall(r'<(hash_[0-9a-f]{38})>', block):
		owner[d] = h

def newmd5(old_md5):
	return hashlib.md5(('mikrotik-interfaces-bits:' + old_md5).encode()).hexdigest()

def newhash(old):
	return old[:11] + newmd5(old[11:])

def remap(block):
	# References to an item can use a different type prefix than its
	# definition (graph template inputs cite items as hash_00...), so map
	# by the md5 part.
	defined = set(h[11:] for h in re.findall(r'<(hash_[0-9a-f]{38})>', block))
	for old in defined:
		block = block.replace(old, newmd5(old))
	return block

# graph template
gt = remap(top[BYTES_GT])
gt = gt.replace('<name>MikroTik - Interfaces - Bytes Tx/Rx</name>', '<name>MikroTik - Interfaces - Traffic (bits/sec)</name>', 1)
gt = gt.replace('Interface Bytes Tx/Rx for |query_intName|', 'Interface Traffic for |query_intName|')
gt = gt.replace('<vertical_label>bytes/sec</vertical_label>', '<vertical_label>bits/sec</vertical_label>')
gt = gt.replace('<text_format>Rx Bytes</text_format>', '<text_format>Rx Traffic</text_format>')
gt = gt.replace('<text_format>Tx Bytes</text_format>', '<text_format>Tx Traffic</text_format>')
gt = re.sub(r'(<task_item_id>hash_[0-9a-f]{38}</task_item_id>(?:(?!</hash_10).)*?<cdef_id>)0(</cdef_id>)', r'\g<1>' + BITS_CDEF + r'\2', gt, flags=re.S)
assert gt.count(BITS_CDEF) >= 4, gt.count(BITS_CDEF)
new_gt = newhash(BYTES_GT)

# data query mapping, cloned from the Bytes Tx/Rx one
dq = top[IFACE_DQ]
mapping = re.search(r'\t\t\t<(hash_110103[0-9a-f]{32})>\n\t\t\t\t<graph_template_id>' + BYTES_GT + r'</graph_template_id>.*?\t\t\t</\1>\n', dq, re.S)
assert mapping
new_map = remap(mapping.group(0)).replace(BYTES_GT, new_gt)
new_map = new_map.replace('<name>MikroTik - Interfaces - Bytes Tx/Rx</name>', '<name>MikroTik - Interfaces - Traffic (bits/sec)</name>', 1)
dq = dq.replace('\t\t</graphs>', new_map + '\t\t</graphs>', 1)

# dependency closure of the data query, by top-level object
want, todo = set(), [IFACE_DQ, BITS_CDEF]
while todo:
	h = todo.pop()
	h = owner.get(h, h)
	if h in want or h not in top or h.startswith('hash_02'):
		continue
	want.add(h)
	body = dq if h == IFACE_DQ else top[h]
	todo.extend(re.findall(r'hash_[0-9a-f]{38}', body))

blocks = [dq if h == IFACE_DQ else top[h] for h in order if h in want]
# graph templates first so the data query mapping resolves the new one
pos = next(i for i, h in enumerate([h for h in order if h in want]) if h == IFACE_DQ)
blocks.insert(pos, gt)

open(dst, 'w', encoding='utf-8').write('<cacti>\n' + ''.join(blocks) + '</cacti>\n')
print('objects:', len(blocks), 'graph template:', new_gt)
