import cv2, numpy as np
im = cv2.imread('/tmp/w/src.png')
g = cv2.cvtColor(im, cv2.COLOR_BGR2GRAY)
th = cv2.morphologyEx(g, cv2.MORPH_TOPHAT, cv2.getStructuringElement(cv2.MORPH_ELLIPSE,(25,25)))
boxes=[(745,60,855,160),(355,185,1250,280),(550,285,1050,360),(580,705,1020,850),(340,848,1260,895),(705,918,895,950)]
mask=np.zeros_like(g)
for x0,y0,x1,y1 in boxes:
    m=(th[y0:y1,x0:x1]>18).astype(np.uint8)*255
    mask[y0:y1,x0:x1]=m
# logo ring is big; fill logo box fully
x0,y0,x1,y1=boxes[0]; 
mask=cv2.dilate(mask,np.ones((5,5),np.uint8),2)
out=cv2.inpaint(im,mask,9,cv2.INPAINT_TELEA)
cv2.imwrite('/tmp/w/clean.png',out); cv2.imwrite('/tmp/w/mask.png',mask)
