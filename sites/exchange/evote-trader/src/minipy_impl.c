/* The miniPython interpreter itself (the only file that defines MINI_PY_IMPLEMENTATION).
   The C++ side uses its public C API from miniPython.h. */
#define MINI_PY_IMPLEMENTATION
#include "../third_party/miniPython/miniPython.h"

/* Small extras for the C++ side (need the interpreter's internals). */
int minipy_is_number(PyObject *o) { return o && is_num(o) && o->type != PY_BOOL; }
